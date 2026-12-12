<?php

declare(strict_types=1);

namespace App\Services\Export\Writers;

use App\Data\Database\Export\RawBytes;

/**
 * Values as text, without losing digits.
 */
final class ValueText
{
    public static function of(bool|int|float|string $value): string
    {
        return match (true) {
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            // A cast to string would round to the "precision" setting.
            is_float($value) && is_finite($value) => (string) json_encode($value),
            default => (string) $value,
        };
    }

    public static function hex(RawBytes $value): string
    {
        return '0x'.strtoupper(bin2hex($value->bytes));
    }

    /**
     * @param  list<string>  $names
     * @return list<string> The names, where a repeated one gets the next free _2, _3…
     */
    public static function uniqueNames(array $names): array
    {
        $taken = array_fill_keys($names, true);
        $seen = [];
        $unique = [];

        foreach ($names as $name) {
            $candidate = $name;

            if (isset($seen[$name])) {
                for ($suffix = 2; isset($taken[$candidate]); $suffix++) {
                    $candidate = $name.'_'.$suffix;
                }
            }

            $taken[$candidate] = $seen[$name] = true;
            $unique[] = $candidate;
        }

        return $unique;
    }
}
