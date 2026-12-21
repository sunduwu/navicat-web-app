<?php

declare(strict_types=1);

namespace App\Data\Backup;

use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupContent;

/**
 * What one backup covers. The names were checked against the database's metadata.
 */
final readonly class BackupContext
{
    /**
     * @param  list<TableReference>  $tables  Empty: the whole database.
     */
    public function __construct(
        public ConnectionConfig $config,
        public string $database,
        public array $tables,
        public BackupContent $content,
        public ?string $serverVersion,
    ) {}

    public function wholeDatabase(): bool
    {
        return $this->tables === [];
    }
}
