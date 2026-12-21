<?php

declare(strict_types=1);

namespace App\Enums\Backup;

/**
 * The engine tools a backup or restore may run (Phase 9B). Nothing else is ever started.
 */
enum BackupTool: string
{
    case MySqlDump = 'mysqldump';
    case MySql = 'mysql';
    case PgDump = 'pg_dump';
    case PgRestore = 'pg_restore';

    /** The .env key that sets the tool's absolute path. */
    public function envKey(): string
    {
        return match ($this) {
            self::MySqlDump => 'BACKUP_MYSQLDUMP',
            self::MySql => 'BACKUP_MYSQL',
            self::PgDump => 'BACKUP_PG_DUMP',
            self::PgRestore => 'BACKUP_PG_RESTORE',
        };
    }

    /**
     * File names the configured path may have.
     *
     * @return list<string>
     */
    public function fileNames(): array
    {
        return [$this->value, $this->value.'.exe'];
    }
}
