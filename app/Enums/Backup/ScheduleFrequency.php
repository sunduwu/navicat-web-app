<?php

declare(strict_types=1);

namespace App\Enums\Backup;

/**
 * How often a backup schedule runs. (Phase 9B)
 */
enum ScheduleFrequency: string
{
    case Daily = 'daily';
    case Weekly = 'weekly';
}
