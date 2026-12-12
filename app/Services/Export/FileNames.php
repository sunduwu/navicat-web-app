<?php

declare(strict_types=1);

namespace App\Services\Export;

/**
 * File names made from table and query names, which may hold anything.
 */
final class FileNames
{
    private const MAX_LENGTH = 100;

    private const RESERVED = '/^(con|prn|aux|nul|com\d|lpt\d)(\.|$)/i';

    /**
     * Without path separators, control characters or names Windows reserves; never empty.
     */
    public static function safe(string $name): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/', '_', mb_scrub($name, 'UTF-8'));
        $name = self::trim(mb_substr(self::trim(ltrim($name, '. ')), 0, self::MAX_LENGTH));

        return match (true) {
            $name === '' => 'export',
            preg_match(self::RESERVED, $name) === 1 => '_'.$name,
            default => $name,
        };
    }

    /**
     * Safe names that differ even where the file system ignores case.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function unique(array $names): array
    {
        $taken = [];
        $unique = [];

        foreach ($names as $name) {
            $base = $candidate = self::safe($name);

            for ($number = 2; isset($taken[mb_strtolower($candidate)]); $number++) {
                $suffix = ' ('.$number.')';
                $candidate = mb_substr($base, 0, self::MAX_LENGTH - strlen($suffix)).$suffix;
            }

            $taken[mb_strtolower($candidate)] = true;
            $unique[] = $candidate;
        }

        return $unique;
    }

    private static function trim(string $name): string
    {
        return rtrim($name, '. ');
    }
}
