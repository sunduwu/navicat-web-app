<?php

declare(strict_types=1);

namespace App\Services\Export;

/**
 * Names Excel accepts for a worksheet: at most 31 characters, without []:*?/\ and
 * without an apostrophe at either end.
 */
final class SheetNames
{
    private const MAX_LENGTH = 31;

    public static function safe(string $name): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F\[\]:*?\/\\\\]/', '_', mb_scrub($name, 'UTF-8'));
        $name = trim(mb_substr(trim($name, "' "), 0, self::MAX_LENGTH), "' ");

        return $name === '' ? 'Sheet' : $name;
    }

    /**
     * The name of a table's nth sheet.
     */
    public static function numbered(string $name, int $number): string
    {
        if ($number === 1) {
            return self::safe($name);
        }

        $suffix = ' ('.$number.')';

        return mb_substr(self::safe($name), 0, self::MAX_LENGTH - strlen($suffix)).$suffix;
    }
}
