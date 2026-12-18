<?php

declare(strict_types=1);

namespace App\Data\Database\Query;

/**
 * Engine-neutral result of one statement.
 *
 * Rows are positional (list of lists) so duplicate column labels survive. Every cell
 * is JSON-safe: null, bool, int, float, string (valid UTF-8) or BinaryValue. Drivers
 * convert engine-specific values (dates, decimals, JSON, spatial, LOB streams) before
 * returning; large integers and decimals are returned as strings to avoid precision loss.
 */
final readonly class QueryResult
{
    /**
     * @param  list<ResultColumn>  $columns  Empty when the statement returned no result set.
     * @param  list<list<scalar|BinaryValue|null>>  $rows
     * @param  int|null  $affectedRows  For DML/DDL, when the engine reports it.
     * @param  bool  $truncated  True when more rows existed than QueryOptions::$maxRows.
     * @param  int|null  $totalRows  Total matching rows for paginated table data, when requested.
     * @param  list<string>  $messages  Engine notices/warnings (user-safe).
     * @param  list<QueryResult>  $moreResults  Further result sets of the same statement (a SQL
     *                                          Server batch), in order; this one is the first.
     */
    public function __construct(
        public array $columns,
        public array $rows,
        public float $executionTimeMs,
        public ?int $affectedRows = null,
        public bool $truncated = false,
        public ?int $totalRows = null,
        public array $messages = [],
        public array $moreResults = [],
    ) {}

    public static function affected(int $affectedRows, float $executionTimeMs): self
    {
        return new self([], [], $executionTimeMs, $affectedRows);
    }

    public function hasResultSet(): bool
    {
        return $this->columns !== [];
    }

    public function rowCount(): int
    {
        return count($this->rows);
    }
}
