<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Contracts\Backup\BackupStrategy;
use App\Enums\DatabaseType;
use App\Exceptions\Backup\BackupFailedException;
use App\Services\Backup\Strategies\CockroachDbBackupStrategy;
use App\Services\Backup\Strategies\MySqlBackupStrategy;
use App\Services\Backup\Strategies\PostgreSqlBackupStrategy;
use App\Services\Backup\Strategies\SqliteBackupStrategy;
use Illuminate\Contracts\Container\Container;

/**
 * The backup strategy of each engine (Phase 9B).
 */
class BackupStrategyFactory
{
    /** @var array<string, BackupStrategy> */
    private array $overrides = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @throws BackupFailedException for an engine without backups
     */
    public function for(DatabaseType $type): BackupStrategy
    {
        if (! $type->supportsBackup()) {
            throw new BackupFailedException('backup_unsupported', (string) $type->backupUnavailableReason());
        }

        if (isset($this->overrides[$type->value])) {
            return $this->overrides[$type->value];
        }

        /** @var BackupStrategy */
        return $this->container->make(match ($type) {
            DatabaseType::MySQL, DatabaseType::MariaDB => MySqlBackupStrategy::class,
            DatabaseType::PostgreSQL => PostgreSqlBackupStrategy::class,
            DatabaseType::CockroachDB => CockroachDbBackupStrategy::class,
            default => SqliteBackupStrategy::class,
        });
    }

    /** Uses another strategy for one engine (tests). */
    public function use(DatabaseType $type, BackupStrategy $strategy): void
    {
        $this->overrides[$type->value] = $strategy;
    }

    /**
     * Refuses table names the database's metadata does not have.
     *
     * @param  list<string>  $known  The database's tables (as the metadata names them).
     * @param  list<string>  $tables
     *
     * @throws BackupFailedException
     */
    public static function validateNames(array $known, string $database, array $tables): void
    {
        $known = array_flip($known);
        foreach ($tables as $table) {
            if (! isset($known[$table])) {
                throw new BackupFailedException('unknown_table', sprintf('Table %s does not exist in %s.', $table, $database));
            }
        }
    }
}
