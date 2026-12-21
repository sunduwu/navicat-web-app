<?php

declare(strict_types=1);

namespace App\Services\Backup\Strategies;

use App\Contracts\Backup\BackupStrategy;
use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\RowExportInterface;
use App\Data\Backup\BackupContext;
use App\Data\Backup\RestoreContext;
use App\Data\Backup\RestoreOutcome;
use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupContent;
use App\Enums\Backup\BackupTool;
use App\Enums\DatabaseObjectType;
use App\Enums\SqlExportContent;
use App\Exceptions\Backup\BackupFailedException;
use App\Exceptions\Database\QueryExecutionException;
use App\Services\Backup\BackupProgress;
use App\Services\Database\DatabaseConnectionManager;

/**
 * CockroachDB, built in: pg_dump does not work against it. A whole-database backup is
 * the server's own SHOW CREATE ALL TYPES / TABLES (dependency order), the functions,
 * then the rows as INSERT statements, and the foreign keys last; a backup of chosen
 * tables is the Phase 7A SQL export of those tables. A restore runs the script.
 */
class CockroachDbBackupStrategy implements BackupStrategy
{
    use EngineDatabases;

    public function __construct(
        private readonly DatabaseConnectionManager $connections,
        private readonly SqlScriptBackup $scripts,
        private readonly int $timeoutSeconds = 7200,
    ) {}

    public function tool(): ?BackupTool
    {
        return null;
    }

    public function backup(BackupContext $context, string $partPath, BackupProgress $progress): void
    {
        $driver = $this->connections->connection($context->config, $context->database);
        if (! $driver instanceof RowExportInterface) {
            throw new BackupFailedException('backup_unsupported', 'This CockroachDB connection cannot write SQL scripts.');
        }

        $progress->phase('dumping');
        if (! $context->wholeDatabase()) {
            $this->scripts->write($driver, $context->tables, $context->content, $partPath, $progress, $this->timeoutSeconds);

            return;
        }

        $tables = array_map(
            static fn ($table): TableReference => new TableReference($table->name, $table->schema ?? 'public'),
            array_values(array_filter($driver->getTables($context->database, 'public'), static fn ($table): bool => $table->kind === DatabaseObjectType::Table)),
        );

        if ($context->content === BackupContent::Data) {
            $this->scripts->write($driver, $tables, BackupContent::Data, $partPath, $progress, $this->timeoutSeconds);

            return;
        }

        [$creates, $constraints] = $this->structure($driver, $context->database);
        $this->scripts->write(
            $driver,
            $context->content === BackupContent::Both ? $tables : [],
            $context->content,
            $partPath,
            $progress,
            $this->timeoutSeconds,
            $creates,
            $constraints,
            SqlExportContent::Data,
        );
    }

    public function restore(RestoreContext $context, string $filePath, BackupProgress $progress): RestoreOutcome
    {
        $progress->phase('restoring');
        $config = $context->config->withDatabase($context->database);
        $this->scripts->run($this->connections->connection($config), $filePath, $progress, $config, $this->timeoutSeconds);

        return new RestoreOutcome;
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
        return $tables === [] ? [] : ['TRUNCATE TABLE '.implode(', ', array_map(fn (TableReference $table): string => $this->quote($table->schema ?? 'public').'.'.$this->quote($table->name), $tables))];
    }

    /**
     * The server's CREATE statements, and the constraints it adds afterwards (foreign
     * keys, kept for after the rows).
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function structure(DatabaseDriverInterface $driver, string $database): array
    {
        $creates = [];
        $constraints = [];

        try {
            foreach ($driver->executeQuery('SHOW CREATE ALL TYPES')->rows as $row) {
                if (is_string($row[0] ?? null)) {
                    $creates[] = rtrim($row[0], "; \n");
                }
            }
        } catch (QueryExecutionException) {
            // Servers before 22.2 have no SHOW CREATE ALL TYPES (nor the enums it lists).
        }

        foreach ($driver->executeQuery('SHOW CREATE ALL TABLES')->rows as $row) {
            if (! is_string($row[0] ?? null)) {
                continue;
            }
            $statement = rtrim($row[0], "; \n");
            if (preg_match('/^ALTER TABLE\b/i', $statement) === 1) {
                $constraints[] = $statement;
            } else {
                $creates[] = $statement;
            }
        }

        foreach ($driver->getRoutines($database, 'public') as $routine) {
            $definition = $driver->getRoutineDefinition($database, $routine->schema, $routine->kind, $routine->specificName);
            if ($definition !== null && $definition !== '') {
                $creates[] = rtrim($definition, "; \n");
            }
        }

        return [$creates, $constraints];
    }
}
