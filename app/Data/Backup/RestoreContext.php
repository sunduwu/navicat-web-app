<?php

declare(strict_types=1);

namespace App\Data\Backup;

use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupContent;
use App\Enums\DatabaseType;

/**
 * Where and how one backup is restored.
 */
final readonly class RestoreContext
{
    /**
     * @param  list<TableReference>  $tables  The backup's tables; empty when it covers the whole database.
     * @param  bool  $original  Into the backup's own database (objects are replaced).
     */
    public function __construct(
        public ConnectionConfig $config,
        public string $database,
        public BackupContent $content,
        public array $tables,
        public bool $keepOwners,
        public DatabaseType $sourceEngine,
        public bool $original = false,
    ) {}
}
