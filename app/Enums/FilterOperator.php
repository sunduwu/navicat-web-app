<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Comparison of one column in the table data viewer's filter. Drivers turn each into
 * engine SQL with the column quoted and the value bound, never interpolated.
 */
enum FilterOperator: string
{
    case Equals = 'eq';
    case NotEquals = 'ne';
    case LessThan = 'lt';
    case LessOrEqual = 'lte';
    case GreaterThan = 'gt';
    case GreaterOrEqual = 'gte';
    case Contains = 'contains';
    case NotContains = 'not_contains';
    case StartsWith = 'starts_with';
    case EndsWith = 'ends_with';
    case IsNull = 'is_null';
    case IsNotNull = 'is_not_null';
    case IsEmpty = 'is_empty';
    case IsNotEmpty = 'is_not_empty';

    /** Whether the condition compares the column with a value the user typed. */
    public function needsValue(): bool
    {
        return ! in_array($this, [self::IsNull, self::IsNotNull, self::IsEmpty, self::IsNotEmpty], true);
    }
}
