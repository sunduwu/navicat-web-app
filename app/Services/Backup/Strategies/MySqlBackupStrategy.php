<?php

declare(strict_types=1);

namespace App\Services\Backup\Strategies;

use App\Contracts\Backup\BackupStrategy;
use App\Data\Backup\BackupContext;
use App\Data\Backup\RestoreContext;
use App\Data\Backup\RestoreOutcome;
use App\Data\Backup\ToolResult;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\DatabaseEndpoint;
use App\Enums\Backup\BackupContent;
use App\Enums\Backup\BackupTool;
use App\Enums\DatabaseType;
use App\Enums\SslMode;
use App\Exceptions\Backup\BackupFailedException;
use App\Services\Backup\BackupProgress;
use App\Services\Backup\BackupTools;
use App\Services\Backup\Files\GzipLines;
use App\Services\Backup\Files\GzipWriter;
use App\Services\Backup\Process\ToolProcess;
use App\Services\Backup\Process\ToolWorkspace;
use App\Services\Database\DatabaseConnectionManager;
use Closure;
use Generator;

/**
 * MySQL and MariaDB (and Aurora MySQL): mysqldump writes the backup, gzip-compressed as
 * it arrives; mysql loads it. The login goes in a private option file, never on the
 * command line.
 */
class MySqlBackupStrategy implements BackupStrategy
{
    use EngineDatabases;

    public const DASH_NAMES = 'Names that begin with “-” cannot be backed up by mysqldump.';

    public function __construct(
        private readonly DatabaseConnectionManager $connections,
        private readonly BackupTools $tools,
        private readonly ToolProcess $process,
        private readonly int $timeoutSeconds,
    ) {}

    public function tool(): BackupTool
    {
        return BackupTool::MySqlDump;
    }

    public function backup(BackupContext $context, string $partPath, BackupProgress $progress): void
    {
        $names = [$context->database, ...array_map(static fn ($table): string => $table->name, $context->tables)];
        foreach ($names as $name) {
            if (str_starts_with($name, '-')) {
                throw new BackupFailedException('unsafe_name', self::DASH_NAMES);
            }
            // A line break would end a comment of the dump and start a client command.
            if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
                throw new BackupFailedException('unsafe_name', 'Names with line breaks or other control characters cannot be backed up.');
            }
        }

        $tool = $this->toolPath(BackupTool::MySqlDump);
        $mariaDb = $this->tools->isMariaDbClient(BackupTool::MySqlDump);

        $arguments = ['--single-transaction', '--hex-blob', '--default-character-set=utf8mb4', '--no-tablespaces', '--verbose'];
        if (! $mariaDb) {
            $arguments[] = '--set-gtid-purged=OFF';
        }
        // Routines and events belong to the database, not to a table: only a backup of the
        // whole database has them. Triggers go with their tables.
        $objects = $context->wholeDatabase() ? ['--routines', '--triggers', '--events'] : ['--triggers'];
        $arguments = [...$arguments, ...match ($context->content) {
            BackupContent::Both => $objects,
            BackupContent::Structure => [...$objects, '--no-data'],
            BackupContent::Data => ['--no-create-info', '--skip-triggers', '--no-create-db'],
        }, ...$names];

        $progress->phase('dumping');
        $writer = new GzipWriter($partPath);
        try {
            $result = $this->runTool($tool, $context->config, $mariaDb, $arguments, null, $progress, static function (string $chunk) use ($writer, $progress): void {
                $progress->bytes($writer->write($chunk));
            });
        } finally {
            $progress->bytes($writer->close());
        }

        if (! $result->succeeded()) {
            throw new BackupFailedException('backup_failed', 'mysqldump failed: '.($result->lastError() ?? 'exit code '.$result->exitCode));
        }
    }

    public function restore(RestoreContext $context, string $filePath, BackupProgress $progress): RestoreOutcome
    {
        $tool = $this->toolPath(BackupTool::MySql);
        $mariaDb = $this->tools->isMariaDbClient(BackupTool::MySql);

        $progress->phase('restoring');
        $input = self::statements($filePath, $context->keepOwners, $progress);
        $result = $this->runTool($tool, $context->config, $mariaDb, ['--default-character-set=utf8mb4', '--binary-mode', '--database='.$context->database], $input, $progress, null);

        if (! $result->succeeded()) {
            throw new BackupFailedException('restore_failed', 'mysql failed: '.($result->lastError() ?? 'exit code '.$result->exitCode));
        }

        return new RestoreOutcome;
    }

    /**
     * Removes the DEFINER clause of a CREATE statement (a restore that does not keep
     * owners: the accounts may not exist on the target). Row data is left alone.
     */
    public static function stripDefiner(string $line): string
    {
        if (str_starts_with($line, 'INSERT INTO ') || stripos($line, 'DEFINER') === false) {
            return $line;
        }

        return (string) preg_replace('/DEFINER\s*=\s*(`[^`]*`|\'[^\']*\'|\S+)@(`[^`]*`|\'[^\']*\'|\S+)\s*/i', '', $line);
    }

    protected function connections(): DatabaseConnectionManager
    {
        return $this->connections;
    }

    protected function quote(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }

    protected function emptyTableStatements(array $tables): array
    {
        return [
            'SET FOREIGN_KEY_CHECKS = 0',
            ...array_map(fn ($table): string => 'TRUNCATE TABLE '.$this->quote($table->name), $tables),
            'SET FOREIGN_KEY_CHECKS = 1',
        ];
    }

    /**
     * @return Generator<int, string>
     */
    private static function statements(string $filePath, bool $keepOwners, BackupProgress $progress): Generator
    {
        foreach (GzipLines::read($filePath, static fn (int $bytes) => $progress->bytes($bytes)) as $line) {
            if (str_starts_with($line, '-- Table structure for table ') || str_starts_with($line, '-- Dumping data for table ')) {
                $progress->object(trim(substr($line, (int) strrpos($line, 'table ') + 6), " `\n\r"));
            }

            yield $keepOwners ? $line : self::stripDefiner($line);
        }
    }

    private function toolPath(BackupTool $tool): string
    {
        return $this->tools->path($tool) ?? throw new BackupFailedException('tool_missing', $tool->value.' is not configured');
    }

    /**
     * @param  list<string>  $arguments
     * @param  iterable<string>|null  $input
     * @param  (Closure(string): void)|null  $stdout
     */
    private function runTool(string $tool, ConnectionConfig $config, bool $mariaDb, array $arguments, ?iterable $input, BackupProgress $progress, ?Closure $stdout): ToolResult
    {
        $endpoint = $this->connections->endpoint($config);
        $workspace = ToolWorkspace::create();

        try {
            $optionFile = $workspace->file('my.cnf', MySqlOptionFile::build($this->login($endpoint, $workspace, $mariaDb)));
            $secrets = array_values(array_filter([$config->password(), $config->ssl?->key()], static fn (?string $secret): bool => $secret !== null && $secret !== ''));

            return $this->process->run(
                [$tool, '--defaults-extra-file='.$optionFile, ...$arguments],
                [],
                $input,
                static function (string $line) use ($progress): void {
                    if (preg_match('/^-- (?:Retrieving table structure for table|Sending SELECT query|Retrieving rows) ?`?([^`.]*)`?/', $line, $match) === 1 && $match[1] !== '') {
                        $progress->object($match[1]);
                    }
                },
                $progress->check(...),
                $this->timeoutSeconds,
                $stdout,
                $secrets,
            );
        } finally {
            $workspace->destroy();
            $endpoint->release();
        }
    }

    /**
     * @return array<string, string>
     */
    private function login(DatabaseEndpoint $endpoint, ToolWorkspace $workspace, bool $mariaDb): array
    {
        $config = $endpoint->config;
        $options = [
            'user' => (string) $config->username,
            'password' => (string) $config->password(),
            'host' => $endpoint->host,
            'port' => (string) $endpoint->port,
        ];

        $ssl = $config->ssl;
        $mode = $ssl->mode ?? SslMode::Disable;
        if ($mode === SslMode::VerifyFull && $config->ssh !== null) {
            throw new BackupFailedException('tls_unsupported', DatabaseType::TUNNEL_VERIFY_FULL_MESSAGE);
        }
        if ($mode === SslMode::Disable) {
            return $options + ($mariaDb ? ['skip-ssl' => ''] : ['ssl-mode' => 'DISABLED']);
        }

        foreach (['ca' => $ssl?->ca(), 'cert' => $ssl?->cert(), 'key' => $ssl?->key()] as $kind => $pem) {
            if ($pem !== null && $pem !== '') {
                $options['ssl-'.$kind] = $workspace->file('ssl-'.$kind.'.pem', $pem);
            }
        }

        $verifies = $mode === SslMode::VerifyCa || $mode === SslMode::VerifyFull;
        if ($verifies && ! isset($options['ssl-ca'])) {
            throw new BackupFailedException('tls_unsupported', 'Verifying the server needs its CA certificate. Upload it in the connection settings, or choose another mode.');
        }

        if ($mariaDb) {
            // MariaDB's client has no "preferred" or CA-only mode: TLS is required, and
            // verifying checks the host name as well (as the app's own connection does).
            return $options + ['ssl' => ''] + ($verifies ? ['ssl-verify-server-cert' => ''] : ['skip-ssl-verify-server-cert' => '']);
        }

        return $options + ['ssl-mode' => match ($mode) {
            SslMode::Prefer => 'PREFERRED',
            SslMode::Require => 'REQUIRED',
            SslMode::VerifyCa => 'VERIFY_CA',
            default => 'VERIFY_IDENTITY',
        }];
    }
}
