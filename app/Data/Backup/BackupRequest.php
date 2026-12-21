<?php

declare(strict_types=1);

namespace App\Data\Backup;

use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupContent;

/**
 * What a user asked to back up.
 */
final readonly class BackupRequest
{
    /**
     * @param  list<TableReference>  $tables  Empty: the whole database.
     */
    public function __construct(
        public string $database,
        public array $tables,
        public BackupContent $content,
    ) {}
}
