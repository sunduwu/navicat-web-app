<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Enums\Backup\ScheduleFrequency;
use App\Services\Backup\ScheduleClock;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class ScheduleClockTest extends TestCase
{
    private function next(ScheduleFrequency $frequency, ?int $weekday, string $time, string $after, string $timezone = 'UTC'): string
    {
        return ScheduleClock::next($frequency, $weekday, $time, CarbonImmutable::parse($after, 'UTC'), $timezone)->utc()->format('Y-m-d H:i D');
    }

    public function test_daily_next_run_today_or_tomorrow(): void
    {
        $this->assertSame('2026-12-22 23:30 Tue', $this->next(ScheduleFrequency::Daily, null, '23:30', '2026-12-22 10:00'));
        $this->assertSame('2026-12-23 02:00 Wed', $this->next(ScheduleFrequency::Daily, null, '02:00', '2026-12-22 10:00'));
        // Exactly at the time: the next one.
        $this->assertSame('2026-12-23 10:00 Wed', $this->next(ScheduleFrequency::Daily, null, '10:00', '2026-12-22 10:00'));
    }

    public function test_weekly_next_run_on_the_weekday(): void
    {
        // 2026-12-22 is a Tuesday (ISO 2).
        $this->assertSame('2026-12-27 03:00 Sun', $this->next(ScheduleFrequency::Weekly, 7, '03:00', '2026-12-22 10:00'));
        $this->assertSame('2026-12-22 12:00 Tue', $this->next(ScheduleFrequency::Weekly, 2, '12:00', '2026-12-22 10:00'));
        $this->assertSame('2026-12-29 09:00 Tue', $this->next(ScheduleFrequency::Weekly, 2, '09:00', '2026-12-22 10:00'));
        $this->assertSame('2026-12-28 00:00 Mon', $this->next(ScheduleFrequency::Weekly, 1, '00:00', '2026-12-22 10:00'));
    }

    public function test_timezone_is_the_app_timezone(): void
    {
        // 02:00 in Manila (UTC+8) is 18:00 UTC the day before.
        $this->assertSame('2026-12-22 18:00 Tue', $this->next(ScheduleFrequency::Daily, null, '02:00', '2026-12-22 10:00', 'Asia/Manila'));
        $this->assertSame('2026-12-23 18:00 Wed', $this->next(ScheduleFrequency::Daily, null, '02:00', '2026-12-22 18:00', 'Asia/Manila'));
    }
}
