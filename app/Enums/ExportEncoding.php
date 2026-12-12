<?php

declare(strict_types=1);

namespace App\Enums;

enum ExportEncoding: string
{
    case Utf8 = 'utf-8';
    case Utf8Bom = 'utf-8-bom';
    case Utf16Le = 'utf-16le';
    case Windows1252 = 'windows-1252';

    /** The name mbstring knows it by; null when the text is UTF-8 already. */
    public function mbName(): ?string
    {
        return match ($this) {
            self::Utf8, self::Utf8Bom => null,
            self::Utf16Le => 'UTF-16LE',
            self::Windows1252 => 'Windows-1252',
        };
    }

    public function byteOrderMark(): string
    {
        return match ($this) {
            self::Utf8Bom => "\xEF\xBB\xBF",
            self::Utf16Le => "\xFF\xFE",
            default => '',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Utf8, self::Utf8Bom => 'UTF-8',
            self::Utf16Le => 'UTF-16LE',
            self::Windows1252 => 'Windows-1252',
        };
    }
}
