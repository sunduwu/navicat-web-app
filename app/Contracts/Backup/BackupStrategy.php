<?php

declare(strict_types=1);

namespace App\Contracts\Backup;

use App\Data\Backup\BackupContext;
use App\Data\Backup\RestoreContext;
use App\Data\Backup\RestoreOutcome;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupTool;
use App\Exceptions\Backup\BackupFailedException;
use App\Services\Backup\BackupProgress;
use App\Services\Backup\BackupStopped;

/**
 * How one engine family is backed up and restored (Phase 9B). Each engine does it its
 * own way: mysqldump/mysql, pg_dump/pg_restore, or built in.
 */
interface BackupStrategy
{
    /** The tool the backup runs (for the history), or null when it is built in. */
    public function tool(): ?BackupTool;

    /**
     * Writes the backup to $partPath.
     *
     * @throws BackupFailedException|BackupStopped
     */
    public function backup(BackupContext $context, string $partPath, BackupProgress $progress): void;

    /**
     * Loads the backup file into the context's database, which exists.
     *
     * @throws BackupFailedException|BackupStopped
     */
    public function restore(RestoreContext $context, string $filePath, BackupProgress $progress): RestoreOutcome;

    /**
     * Creates an empty database; refuses a name that exists.
     *
     * @throws BackupFailedException
     */
    public function createDatabase(ConnectionConfig $config, string $name): void;

    public function databaseExists(ConnectionConfig $config, string $name): bool;

    /**
     * Empties the tables before a data-only restore into the original database.
     *
     * @param  list<TableReference>  $tables
     */
    public function emptyTables(ConnectionConfig $config, string $database, array $tables): void;
}
