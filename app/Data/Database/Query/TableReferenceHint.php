<?php

declare(strict_types=1);

namespace App\Data\Database\Query;

/**
 * Best-effort origin of a result column (table + column), when the engine reports it.
 */
final readonly class TableReferenceHint
{
    public function __construct(
        public string $table,
        public string $column,
        public ?string $schema = null,
    ) {}
}
