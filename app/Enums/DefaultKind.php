<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How a column default is given in the table designer (Phase 6A).
 */
enum DefaultKind: string
{
    /** No DEFAULT clause. */
    case None = 'none';
    /** DEFAULT NULL. */
    case Null = 'null';
    /** A value, quoted as a literal by the driver. */
    case Literal = 'literal';
    /** An expression from the engine's allowlist (CURRENT_TIMESTAMP, now()…). */
    case Expression = 'expression';
    /** An existing default the designer cannot classify, kept exactly as read. */
    case Preserved = 'preserved';
}
