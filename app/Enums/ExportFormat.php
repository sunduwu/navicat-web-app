<?php

declare(strict_types=1);

namespace App\Enums;

enum ExportFormat: string
{
    case Csv = 'csv';
    case Txt = 'txt';
    case Json = 'json';
    case Xml = 'xml';
    case Sql = 'sql';
    case Xlsx = 'xlsx';

    public function extension(): string
    {
        return $this->value;
    }

    public function mime(): string
    {
        return match ($this) {
            self::Csv => 'text/csv',
            self::Txt => 'text/plain',
            self::Json => 'application/json',
            self::Xml => 'application/xml',
            self::Sql => 'application/sql',
            self::Xlsx => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        };
    }

    public function needsZip(): bool
    {
        return $this === self::Xlsx;
    }
}
