<?php

declare(strict_types=1);

namespace App\Data\Database\Records;

use App\Data\Database\Query\QueryResult;
use App\Data\Database\Query\SortClause;

/**
 * One page of table rows, in the order of TableShape::$columns.
 */
final readonly class TablePage
{
    /**
     * @param  list<SortClause>  $orderBy  The order used (the key when none was asked for).
     */
    public function __construct(
        public TableShape $shape,
        public QueryResult $result,
        public int $page,
        public int $perPage,
        public array $orderBy,
        public bool $readOnly,
    ) {}

    /** Whether rows follow this page ("truncated" means the extra row was read). */
    public function hasMore(): bool
    {
        return $this->result->truncated;
    }
}
