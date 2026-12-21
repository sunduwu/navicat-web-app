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
use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupContent;
use App\Enums\Backup\BackupTool;
use App\Enums\DatabaseType;
use App\Enums\SslMode;
use App\Exceptions\Backup\BackupFailedException;
use App\Services\Backup\BackupProgress;
use App\Services\Backup\BackupTools;
use App\Services\Backup\Process\ToolProcess;
use App\Services\Backup\Process\ToolWorkspace;
use App\Services\Database\DatabaseConnectionManager;
use Closure;

/**
 * PostgreSQL (and Aurora PostgreSQL): pg_dump writes a custom-format archive (already
 * compressed) and pg_restore loads it. The whole connection is one conninfo string built
 * here, so no name can turn into a connection setting; the password is in a private
 * PGPASSFILE.
 */
class PostgreSqlBackupStrategy implements BackupStrategy
{
    use EngineDatabases;

    private const ERRORS_KEPT = 50;

    public function __construct(
        private readonly DatabaseConnectionManager $connections,
        private readonly BackupTools $tools,
        private readonly ToolProcess $process,
        private readonly int $timeoutSeconds,
    ) {}

    public function tool(): BackupTool
    {
        return BackupTool::PgDump;
    }

    public function backup(BackupContext $context, string $partPath, BackupProgress $progress): void
    {
        $availability = $this->tools->availability(DatabaseType::PostgreSQL, $context->serverVersion);
        if (! $availability->available) {
            throw new BackupFailedException('tool_unavailable', (string) $availability->reason);
        }

        $arguments = ['--format=custom', '--verbose', '--no-password', '--file='.$partPath];
        $tail = [...match ($context->content) {
            BackupContent::Both => [],
            BackupContent::Structure => ['--schema-only'],
            BackupContent::Data => ['--data-only'],
        }, ...array_map(static fn (TableReference $table): string => '--table='.self::pattern($table), $context->tables)];

        $progress->phase('dumping');
        $result = $this->runTool(
            (string) $this->tools->path(BackupTool::PgDump),
            $context->config,
            $context->database,
            $arguments,
            $tail,
            $progress,
            static function () use ($partPath, $progress): void {
                clearstatcache(true, $partPath);
                $progress->bytes(is_file($partPath) ? (int) filesize($partPath) : 0);
            },
        );

        if (! $result->succeeded()) {
            throw new BackupFailedException('backup_failed', 'pg_dump failed: '.($result->lastError() ?? 'exit code '.$result->exitCode));
        }
    }

    public function restore(RestoreContext $context, string $filePath, BackupProgress $progress): RestoreOutcome
    {
        $tool = $this->tools->path(BackupTool::PgRestore) ?? throw new BackupFailedException('tool_missing', 'pg_restore is not configured');

        $extra = [];
        if ($context->content === BackupContent::Data) {
            $extra[] = '--data-only';
        } elseif ($context->original && $context->content === BackupContent::Both) {
            // Into the original database: the backup's objects replace the ones there.
            array_push($extra, '--clean', '--if-exists');
        }
        if (! $context->keepOwners) {
            array_push($extra, '--no-owner', '--no-privileges');
        }

        $progress->phase('restoring');
        $errors = [];
        $result = $this->runTool($tool, $context->config, $context->database, ['--verbose', '--no-password'], [...$extra, $filePath], $progress, null, $errors);

        if ($result->succeeded()) {
            return new RestoreOutcome;
        }

        // pg_restore goes on after an error and says so at the end: what it could not
        // create (often an owner or extension) is reported, and the rest is restored.
        foreach ($result->stderrTail as $line) {
            if (preg_match('/errors ignored on restore: \d+/', $line) === 1 && $errors !== []) {
                return new RestoreOutcome($errors);
            }
        }

        throw new BackupFailedException('restore_failed', 'pg_restore failed: '.($result->lastError() ?? 'exit code '.$result->exitCode));
    }

    /**
     * A pg_dump --table pattern that matches exactly this table: each part in double
     * quotes, where pattern characters (* ? . and regular expressions) are literal.
     */
    public static function pattern(TableReference $table): string
    {
        $quote = static fn (string $part): string => '"'.str_replace('"', '""', $part).'"';

        return $quote($table->schema ?? 'public').'.'.$quote($table->name);
    }

    protected function connections(): DatabaseConnectionManager
    {
        return $this->connections;
    }

    protected function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    protected function emptyTableStatements(array $tables): array
    {
        if ($tables === []) {
            return [];
        }

        // One statement, without CASCADE: tables outside the backup are never emptied.
        return ['TRUNCATE TABLE '.implode(', ', array_map(fn (TableReference $table): string => $this->quote($table->schema ?? 'public').'.'.$this->quote($table->name), $tables))];
    }

    /**
     * @param  list<string>  $arguments  Before the connection.
     * @param  list<string>  $tail  After it.
     * @param  (Closure(): void)|null  $beforeCheck
     * @param  list<string>  $errors  Gets the "pg_restore: error:" lines.
     */
    private function runTool(string $tool, ConnectionConfig $config, string $database, array $arguments, array $tail, BackupProgress $progress, ?Closure $beforeCheck, array &$errors = []): ToolResult
    {
        $endpoint = $this->connections->endpoint($config);
        $workspace = ToolWorkspace::create();

        try {
            $conninfo = $this->conninfo($endpoint, $workspace, $database);
            $passfile = $workspace->file('pgpass', sprintf("*:*:*:%s:%s\n", self::passEscape((string) $config->username), self::passEscape((string) $config->password())));
            $secrets = array_values(array_filter([$config->password(), $config->ssl?->key()], static fn (?string $secret): bool => $secret !== null && $secret !== ''));

            return $this->process->run(
                [$tool, ...$arguments, '--dbname='.$conninfo, ...$tail],
                ['PGPASSFILE' => $passfile, 'PGCLIENTENCODING' => 'UTF8'],
                null,
                static function (string $line) use ($progress, &$errors): void {
                    if (preg_match('/^pg_(?:dump|restore): (?:dumping contents of table|processing data for table|creating [A-Z ]+) "([^"]+)"/', $line, $match) === 1) {
                        $progress->object($match[1]);
                    }
                    if (str_starts_with($line, 'pg_restore: error:') && count($errors) < self::ERRORS_KEPT) {
                        $errors[] = $line;
                    }
                },
                static function () use ($beforeCheck, $progress): void {
                    if ($beforeCheck !== null) {
                        $beforeCheck();
                    }
                    $progress->check();
                },
                $this->timeoutSeconds,
                null,
                $secrets,
            );
        } finally {
            $workspace->destroy();
            $endpoint->release();
        }
    }

    /**
     * The libpq connection string, the way the app's own driver connects: through a
     * tunnel, hostaddr is its local end and host stays the server's name (what
     * verify-full checks); otherwise hostaddr pins the address the policy allowed.
     */
    private function conninfo(DatabaseEndpoint $endpoint, ToolWorkspace $workspace, string $database): string
    {
        $config = $endpoint->config;
        $tunnelled = $config->ssh !== null;
        $host = $tunnelled ? (string) $config->host : $endpoint->host;

        $parts = ['host' => $host];
        if ($tunnelled) {
            $parts['hostaddr'] = $endpoint->host;
        } elseif ($config->resolvedAddress !== null && $config->resolvedAddress !== $host) {
            $parts['hostaddr'] = $config->resolvedAddress;
        }
        $parts += [
            'port' => (string) $endpoint->port,
            'user' => (string) $config->username,
            'dbname' => $database,
            'connect_timeout' => (string) $config->connectTimeoutSeconds,
            'application_name' => 'dbstudio-backup',
        ];

        $ssl = $config->ssl;
        $mode = $ssl->mode ?? SslMode::Prefer;
        $parts['sslmode'] = match ($mode) {
            SslMode::Disable => 'disable',
            SslMode::Prefer => 'prefer',
            SslMode::Require => 'require',
            SslMode::VerifyCa => 'verify-ca',
            SslMode::VerifyFull => 'verify-full',
        };

        $ca = $ssl?->ca() ?? '';
        $cert = $ssl?->cert() ?? '';
        $key = $ssl?->key() ?? '';
        if ($mode === SslMode::VerifyCa || $mode === SslMode::VerifyFull) {
            if ($ca === '') {
                throw new BackupFailedException('tls_unsupported', 'Verifying the server needs its CA certificate. Upload it in the connection settings, or choose another mode.');
            }
            // Only here: with a root certificate, libpq "require" would verify too.
            $parts['sslrootcert'] = $workspace->file('root.crt', $ca);
        }
        if ($mode !== SslMode::Disable && $cert !== '' && $key !== '') {
            $parts['sslcert'] = $workspace->file('client.crt', $cert);
            $parts['sslkey'] = $workspace->file('client.key', $key);
        }

        $conninfo = [];
        foreach ($parts as $name => $value) {
            if (preg_match('/[\x00-\x1F]/', $value) === 1) {
                throw new BackupFailedException('unsafe_name', 'A connection setting contains characters that are not allowed.');
            }
            $conninfo[] = $name."='".addcslashes($value, "'\\")."'";
        }

        return implode(' ', $conninfo);
    }

    private static function passEscape(string $value): string
    {
        return addcslashes($value, ':\\');
    }
}
