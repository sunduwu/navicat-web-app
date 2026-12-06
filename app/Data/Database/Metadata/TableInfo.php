<?php

declare(strict_types=1);

namespace App\Data\Database\Metadata;

use App\Enums\DatabaseObjectType;

final readonly class TableInfo
{
    /**
     * @param  DatabaseObjectType  $kind  Table, View or MaterializedView.
     * @param  int|null  $rowEstimate  Engine statistics estimate; never an exact COUNT(*).
     * @param  string|null  $engine  Storage engine where applicable (e.g. InnoDB).
     */
    public function __construct(
        public string $name,
        public ?string $schema = null,
        public DatabaseObjectType $kind = DatabaseObjectType::Table,
        public ?string $comment = null,
        public ?int $rowEstimate = null,
        public ?string $engine = null,
    ) {}
}
