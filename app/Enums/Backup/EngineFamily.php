<?php

declare(strict_types=1);

namespace App\Enums\Backup;

use App\Enums\DatabaseType;

/**
 * Engines whose backups load into one another (Phase 9B).
 */
enum EngineFamily: string
{
    case MySql = 'mysql';
    case PostgreSql = 'pgsql';
    case CockroachDb = 'cockroachdb';
    case Sqlite = 'sqlite';
    case None = 'none';

    public static function of(DatabaseType $type): self
    {
        return match ($type) {
            DatabaseType::MySQL, DatabaseType::MariaDB => self::MySql,
            DatabaseType::PostgreSQL => self::PostgreSql,
            DatabaseType::CockroachDB => self::CockroachDb,
            DatabaseType::SQLite => self::Sqlite,
            default => self::None,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::MySql => 'a MySQL or MariaDB',
            self::PostgreSql => 'a PostgreSQL',
            self::CockroachDb => 'a CockroachDB',
            self::Sqlite => 'an SQLite',
            self::None => 'a matching',
        };
    }

    /**
     * MariaDB and MySQL dumps share a format, but each has syntax the other refuses.
     */
    public static function crossFlavourWarning(DatabaseType $from, DatabaseType $to): ?string
    {
        return match (true) {
            $from === DatabaseType::MariaDB && $to === DatabaseType::MySQL => 'This backup comes from MariaDB; MariaDB dumps often fail to load into MySQL.',
            $from === DatabaseType::MySQL && $to === DatabaseType::MariaDB => 'This backup comes from MySQL; MySQL dumps often fail to load into MariaDB.',
            default => null,
        };
    }
}
