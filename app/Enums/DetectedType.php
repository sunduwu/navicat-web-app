<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What the values of a file's field look like.
 */
enum DetectedType: string
{
    case Integer = 'integer';
    case Decimal = 'decimal';
    case Boolean = 'boolean';
    case Date = 'date';
    case DateTime = 'datetime';
    case Text = 'text';
    case Binary = 'binary';
}
