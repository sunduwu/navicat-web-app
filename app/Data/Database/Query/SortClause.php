<?php

declare(strict_types=1);

namespace App\Data\Database\Query;

use App\Enums\SortDirection;

/**
 * Sort on a column NAME. Drivers must verify the column exists (via introspection)
 * and quote it with quoteIdentifier(); it is never interpolated raw.
 */
final readonly class SortClause
{
    public function __construct(
        public string $column,
        public SortDirection $direction = SortDirection::Ascending,
    ) {}
}
