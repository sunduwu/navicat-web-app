<?php

declare(strict_types=1);

namespace App\Data\Database\Records;

use App\Data\Database\Query\QueryResult;

/**
 * SQL with positional placeholders (?) and the values to bind to them, in order.
 */
final readonly class BoundStatement
{
    /**
     * @param  list<scalar|null>  $bindings
     * @param  bool  $selectsRowCount  The SQL ends by selecting its own row count (SQL Server:
     *                                 a trigger's counts would add to the reported one).
     */
    public function __construct(
        public string $sql,
        public array $bindings = [],
        public bool $selectsRowCount = false,
    ) {}

    /**
     * Rows the statement itself changed: the reported count, or the count it selected
     * last; null when there is none.
     */
    public function affectedRows(QueryResult $result): ?int
    {
        if (! $this->selectsRowCount) {
            return $result->affectedRows;
        }

        $sets = array_values(array_filter([$result, ...$result->moreResults], static fn (QueryResult $set): bool => $set->hasResultSet()));
        $count = $sets === [] ? null : ($sets[count($sets) - 1]->rows[0][0] ?? null);

        return is_numeric($count) ? (int) $count : null;
    }
}
