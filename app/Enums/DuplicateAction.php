<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What an import does with a row whose key a row of the table already has.
 */
enum DuplicateAction: string
{
    /** The row is bad. */
    case Report = 'report';
    /** The existing row stays as it is. */
    case Keep = 'keep';
    /** The existing row takes the mapped values. */
    case Update = 'update';
}
