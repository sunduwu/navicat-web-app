<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a column of a table holds, as far as checking a value from a file goes.
 */
enum ImportValueKind: string
{
    case Integer = 'integer';
    case Decimal = 'decimal';
    case Float = 'float';
    case Boolean = 'boolean';
    case Date = 'date';
    case DateTime = 'datetime';
    case Time = 'time';
    case Binary = 'binary';
    case Text = 'text';
    /** A type the import does not know: the value goes to the server as text. */
    case Other = 'other';
}
