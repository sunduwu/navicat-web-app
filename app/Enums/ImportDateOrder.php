<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How the dates of a file are written.
 */
enum ImportDateOrder: string
{
    /** Year-month-day; the server reads them. */
    case Iso = 'iso';
    case Dmy = 'dmy';
    case Mdy = 'mdy';

    public function label(): string
    {
        return match ($this) {
            self::Iso => 'year-month-day',
            self::Dmy => 'day/month/year',
            self::Mdy => 'month/day/year',
        };
    }
}
