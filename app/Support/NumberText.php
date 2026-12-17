<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Numbers as text, without going through a float.
 */
final class NumberText
{
    private const MAX_EXPONENT = 400;

    /**
     * A number with an exponent written out in full ("1.25e3" → "1250"), without zeros
     * after the point that only the exponent's form put there ("1.0e-5" → "0.00001"). Anything else,
     * and an exponent beyond every column type, is returned unchanged.
     */
    public static function plain(string $text): string
    {
        if (preg_match('/^([+-]?)(\d+)(?:\.(\d+))?[eE]([+-]?\d{1,9})$/D', $text, $match) !== 1 || abs((int) $match[4]) > self::MAX_EXPONENT) {
            return $text;
        }

        $digits = $match[2].$match[3];
        $point = strlen($match[2]) + (int) $match[4];

        if ($point <= 0) {
            $digits = str_repeat('0', 1 - $point).$digits;
            $point = 1;
        } elseif ($point > strlen($digits)) {
            $digits = str_pad($digits, $point, '0');
        }

        $whole = ltrim(substr($digits, 0, $point), '0');
        $fraction = rtrim(substr($digits, $point), '0');

        return ($match[1] === '-' ? '-' : '').($whole === '' ? '0' : $whole).($fraction === '' ? '' : '.'.$fraction);
    }
}
