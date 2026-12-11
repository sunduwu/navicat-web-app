<?php

declare(strict_types=1);

namespace App\Data\Database\Query;

use App\Enums\FilterOperator;
use InvalidArgumentException;

/**
 * One condition of a table data filter, on a column NAME. Drivers verify the column
 * exists, quote it with quoteIdentifier() and bind the value.
 */
final readonly class FilterCondition
{
    public function __construct(
        public string $column,
        public FilterOperator $operator,
        public ?string $value = null,
    ) {
        if ($operator->needsValue() && $value === null) {
            throw new InvalidArgumentException(sprintf('The "%s" filter needs a value.', $operator->value));
        }
    }
}
