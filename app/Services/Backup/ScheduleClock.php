<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Enums\Backup\ScheduleFrequency;
use Carbon\CarbonImmutable;

/**
 * When a backup schedule runs next. The time of day is in the app's timezone.
 */
final class ScheduleClock
{
    /**
     * The first run strictly after $after.
     *
     * @param  int|null  $weekday  ISO day (1 = Monday) for weekly schedules.
     */
    public static function next(ScheduleFrequency $frequency, ?int $weekday, string $time, CarbonImmutable $after, string $timezone): CarbonImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', $time) + [0, 0]);
        $local = $after->setTimezone($timezone);
        $candidate = $local->setTime($hour, $minute);

        if ($frequency === ScheduleFrequency::Weekly) {
            $candidate = $candidate->addDays((($weekday ?? 1) - $candidate->dayOfWeekIso + 7) % 7);
            if ($candidate <= $local) {
                $candidate = $candidate->addWeek();
            }
        } elseif ($candidate <= $local) {
            $candidate = $candidate->addDay();
        }

        return $candidate->utc();
    }
}
