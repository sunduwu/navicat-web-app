<?php

declare(strict_types=1);

namespace App\Data\Database\Query;

use InvalidArgumentException;

/**
 * Server-side pagination, sorting and filtering request for the table data viewer.
 *
 * Every column name (selected, sorted, filtered) is checked against the table's columns
 * by the driver; values and the search text are bound parameters.
 */
final readonly class TableDataRequest
{
    /**
     * @param  list<SortClause>  $orderBy
     * @param  list<string>|null  $columns  Subset of columns to select; null means all.
     * @param  bool  $withTotal  Whether to compute totalRows (may be expensive on large tables).
     * @param  RowFilter|null  $filter  Column conditions (WHERE).
     * @param  string|null  $search  Text that any column must contain (case-insensitive where the engine allows).
     */
    public function __construct(
        public int $page = 1,
        public int $perPage = 100,
        public array $orderBy = [],
        public ?array $columns = null,
        public bool $withTotal = false,
        public ?RowFilter $filter = null,
        public ?string $search = null,
    ) {
        if ($page < 1) {
            throw new InvalidArgumentException('page must be at least 1.');
        }

        if ($perPage < 1) {
            throw new InvalidArgumentException('perPage must be at least 1.');
        }
    }

    /** The search text, or null when there is nothing to search for. */
    public function searchText(): ?string
    {
        $search = $this->search === null ? '' : trim($this->search);

        return $search === '' ? null : $search;
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }
}
