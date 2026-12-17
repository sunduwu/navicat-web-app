<?php

declare(strict_types=1);

namespace App\Enums;

enum ImportFormat: string
{
    case Csv = 'csv';
    case Txt = 'txt';
    case Json = 'json';
    case Xml = 'xml';
    case Xlsx = 'xlsx';
    case Sql = 'sql';

    public function needsZip(): bool
    {
        return $this === self::Xlsx;
    }

    /** What the number of a record in the report counts. */
    public function positionName(): string
    {
        return match ($this) {
            self::Xlsx => 'row',
            self::Xml => 'record',
            default => 'line',
        };
    }
}
