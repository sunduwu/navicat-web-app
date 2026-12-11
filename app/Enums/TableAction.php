<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Table-level actions offered from the explorer (Phase 6A).
 */
enum TableAction: string
{
    case Rename = 'rename';
    case Truncate = 'truncate';
    case Drop = 'drop';
}
