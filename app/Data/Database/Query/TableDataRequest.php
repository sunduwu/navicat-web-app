<?php

declare(strict_types=1);

namespace App\Data\Database\Query;

use InvalidArgumentException;

/**
 * Server-side pagination/sorting request for the table data viewer.
 * Column filters are added in Phase 5 as an optional parameter (backward compatible).
 */
final readonly class TableDataRequest
{
    /**
     * @param  list<SortClause>  $orderBy
     * @param  list<string>|null  $columns  Subset of columns to select; null means all.
     * @param  bool  $withTotal  Whether to compute totalRows (may be expensive on large tables).
     */
    public function __construct(
        public int $page = 1,
        public int $perPage = 100,
        public array $orderBy = [],
        public ?array $columns = null,
        public bool $withTotal = false,
    ) {
        if ($page < 1) {
            throw new InvalidArgumentException('page must be at least 1.');
        }

        if ($perPage < 1) {
            throw new InvalidArgumentException('perPage must be at least 1.');
        }
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }
}
