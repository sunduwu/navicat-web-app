<?php

declare(strict_types=1);

namespace App\Data\Import;

/**
 * A field of the file that goes into a column of the table.
 */
final readonly class ColumnMapping
{
    public function __construct(
        public string $field,
        public string $column,
    ) {}
}
