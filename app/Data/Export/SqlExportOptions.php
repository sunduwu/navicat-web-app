<?php

declare(strict_types=1);

namespace App\Data\Export;

use App\Enums\SqlExportContent;

final readonly class SqlExportOptions
{
    /**
     * @param  bool  $dropTables  Start with DROP TABLE IF EXISTS (only with the structure).
     */
    public function __construct(
        public SqlExportContent $content = SqlExportContent::StructureAndData,
        public bool $dropTables = false,
    ) {}
}
