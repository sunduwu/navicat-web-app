<?php

declare(strict_types=1);

namespace App\Data\Database\Query;

/**
 * Conditions of the table data viewer's filter, all combined with AND (matchAll) or OR.
 */
final readonly class RowFilter
{
    /**
     * @param  list<FilterCondition>  $conditions
     */
    public function __construct(
        public array $conditions,
        public bool $matchAll = true,
    ) {}

    public function isEmpty(): bool
    {
        return $this->conditions === [];
    }
}
