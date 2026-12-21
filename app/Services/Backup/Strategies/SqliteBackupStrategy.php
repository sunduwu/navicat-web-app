<?php

declare(strict_types=1);

namespace App\Services\Backup\Strategies;

use App\Contracts\Backup\BackupStrategy;
use App\Contracts\Database\RowExportInterface;
use App\Data\Backup\BackupContext;
use App\Data\Backup\RestoreContext;
use App\Data\Backup\RestoreOutcome;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupContent;
use App\Enums\Backup\BackupTool;
use App\Exceptions\Backup\BackupFailedException;
use App\Services\Backup\BackupProgress;
use App\Services\Backup\Files\GzipWriter;
use App\Services\Database\ConnectionPolicy;
use App\Services\Database\DatabaseConnectionManager;
use SQLite3;
use Throwable;

/**
 * SQLite, built in. A backup of the whole database with its data is SQLite's own
 * online backup of the file, gzip-compressed; anything smaller is an SQL script. A
 * restore into a new database writes a new file beside the connection's file; into the
 * original, the file is replaced only once the restored copy is checked.
 */
class SqliteBackupStrategy implements BackupStrategy
{
    private const NAME = '/^[A-Za-z0-9_][A-Za-z0-9_-]{0,99}$/';

    private const DAMAGED = 'This backup file is damaged or missing.';

    public function __construct(
        private readonly DatabaseConnectionManager $connections,
        private readonly ConnectionPolicy $policy,
        private readonly SqlScriptBackup $scripts,
        private readonly int $timeoutSeconds = 7200,
    ) {}

    public function tool(): ?BackupTool
    {
        return null;
    }

    public function backup(BackupContext $context, string $partPath, BackupProgress $progress): void
    {
        $source = $this->file($context->config);

        if ($context->wholeDatabase() && $context->content === BackupContent::Both) {
            $progress->phase('copying');
            $this->copyFile($source, $partPath, $progress);

            return;
        }

        $driver = $this->connections->connection($context->config);
        if (! $driver instanceof RowExportInterface) {
            throw new BackupFailedException('backup_unsupported', 'This SQLite connection cannot write SQL scripts.');
        }

        $tables = $context->tables;
        if ($context->wholeDatabase()) {
            $tables = array_map(static fn ($table): TableReference => new TableReference($table->name), array_values(array_filter(
                $driver->getTables('main'),
                static fn ($table): bool => $table->kind->value === 'table',
            )));
        }

        $progress->phase('dumping');
        $this->scripts->write($driver, $tables, $context->content, $partPath, $progress, $this->timeoutSeconds, [], $context->content === BackupContent::Data ? [] : $this->schemaObjects($source, $context->wholeDatabase() ? null : $tables));
    }

    public function restore(RestoreContext $context, string $filePath, BackupProgress $progress): RestoreOutcome
    {
        $target = $context->original ? $this->file($context->config) : $this->sibling($context->config, $context->database);
        $progress->phase('restoring');

        if (str_ends_with($filePath, '.sqlite.gz')) {
            $this->replaceFile($context->config, $filePath, $target, $progress);

            return new RestoreOutcome;
        }

        $config = $context->config->withFilePath($target);
        $this->scripts->run($this->connections->connection($config), $filePath, $progress, $config, $this->timeoutSeconds);
        $this->connections->disconnect($config->id);

        return new RestoreOutcome;
    }

    public function databaseExists(ConnectionConfig $config, string $name): bool
    {
        return is_file($this->sibling($config, $name));
    }

    public function createDatabase(ConnectionConfig $config, string $name): void
    {
        $path = $this->sibling($config, $name);
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            throw new BackupFailedException('database_exists', sprintf('Database %s already exists.', $name));
        }
        fclose($handle);
    }

    public function emptyTables(ConnectionConfig $config, string $database, array $tables): void
    {
        $driver = $this->connections->connection($config);
        foreach ($tables as $table) {
            $driver->executeQuery('DELETE FROM "'.str_replace('"', '""', $table->name).'"');
        }
    }

    /**
     * The connection's file, checked by the connection policy.
     */
    private function file(ConnectionConfig $config): string
    {
        return (string) $this->policy->authorize($config)->filePath;
    }

    /**
     * "<name>.sqlite" in the folder of the connection's file (an allowed folder).
     */
    private function sibling(ConnectionConfig $config, string $name): string
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new BackupFailedException('invalid_name', 'A database name may only hold letters, digits, “_” and “-”.');
        }

        $path = dirname($this->file($config)).DIRECTORY_SEPARATOR.$name.'.sqlite';

        return (string) $this->policy->authorize($config->withFilePath($path))->filePath;
    }

    private function copyFile(string $source, string $partPath, BackupProgress $progress): void
    {
        $copy = $partPath.'.sqlite';
        try {
            $from = new SQLite3($source, SQLITE3_OPEN_READONLY);
            $to = new SQLite3($copy);
            $copied = $from->backup($to);
            $from->close();
            $to->close();
        } catch (Throwable) {
            $copied = false;
        }
        if (! $copied) {
            @unlink($copy);

            throw new BackupFailedException('backup_failed', 'SQLite could not copy the database file.');
        }

        $progress->check();
        $writer = new GzipWriter($partPath);
        $handle = fopen($copy, 'rb');
        try {
            while ($handle !== false && ! feof($handle)) {
                $progress->bytes($writer->write((string) fread($handle, 1048576)));
                $progress->check();
            }
        } finally {
            if ($handle !== false) {
                fclose($handle);
            }
            $progress->bytes($writer->close());
            @unlink($copy);
        }
    }

    private function replaceFile(ConnectionConfig $config, string $filePath, string $target, BackupProgress $progress): void
    {
        $temporary = dirname($target).DIRECTORY_SEPARATOR.'.'.basename($target).'.restore-'.bin2hex(random_bytes(6));

        try {
            $in = @gzopen($filePath, 'rb');
            $out = @fopen($temporary, 'xb');
            if ($in === false || $out === false) {
                throw new BackupFailedException('backup_damaged', self::DAMAGED);
            }
            while (! gzeof($in)) {
                $chunk = gzread($in, 1048576);
                if ($chunk === false) {
                    throw new BackupFailedException('backup_damaged', self::DAMAGED);
                }
                if (fwrite($out, $chunk) !== strlen($chunk)) {
                    throw new BackupFailedException('disk_write_failed', 'The restored database file could not be written.');
                }
                $position = gztell($in);
                $progress->bytes($position === false ? 0 : $position);
                $progress->check();
            }
            gzclose($in);
            fclose($out);

            if (! self::isSqliteFile($temporary)) {
                throw new BackupFailedException('backup_damaged', self::DAMAGED);
            }

            // Nothing may hold the old file open while it is replaced.
            $this->connections->disconnect($config->id);
            foreach (['-wal', '-shm', '-journal'] as $suffix) {
                @unlink($target.$suffix);
            }
            if (! @rename($temporary, $target)) {
                throw new BackupFailedException('restore_failed', 'The database file could not be replaced; it may be open elsewhere.');
            }
        } finally {
            @unlink($temporary);
        }
    }

    private static function isSqliteFile(string $path): bool
    {
        if (file_get_contents($path, false, null, 0, 16) !== "SQLite format 3\0") {
            return false;
        }

        try {
            $database = new SQLite3($path, SQLITE3_OPEN_READONLY);
            $result = $database->querySingle('PRAGMA quick_check');
            $database->close();

            return $result === 'ok';
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Views and triggers, as SQLite keeps them; for chosen tables, only their triggers.
     *
     * @param  list<TableReference>|null  $tables
     * @return list<string>
     */
    private function schemaObjects(string $source, ?array $tables): array
    {
        $database = new SQLite3($source, SQLITE3_OPEN_READONLY);
        try {
            $result = $database->query("SELECT type, name, tbl_name, sql FROM sqlite_master WHERE type IN ('view', 'trigger') AND sql IS NOT NULL ORDER BY rowid");
            $wanted = $tables === null ? null : array_flip(array_map(static fn (TableReference $table): string => strtolower($table->name), $tables));
            $statements = [];
            while ($result !== false && ($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
                if ($wanted !== null && ($row['type'] === 'view' || ! isset($wanted[strtolower((string) $row['tbl_name'])]))) {
                    continue;
                }
                // Dropped first, so the script also loads over the original database.
                $statements[] = sprintf('DROP %s IF EXISTS "%s"', strtoupper((string) $row['type']), str_replace('"', '""', (string) $row['name']));
                $statements[] = (string) $row['sql'];
            }

            return $statements;
        } finally {
            $database->close();
        }
    }
}
