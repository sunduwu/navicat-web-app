<?php

declare(strict_types=1);

namespace App\Data\Import;

/**
 * Stands for a field that a record does not have: its column gets the default.
 */
enum MissingValue
{
    case Value;
}
