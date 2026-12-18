<?php

declare(strict_types=1);

namespace App\Drivers\SQLServer;

/**
 * Values SQL Server would store differently from what was written, found before they
 * are sent (record editing and imports). The server itself reports values it cannot
 * convert at all; these are the ones it would change without an error:
 *
 * - char/varchar/text in a non-UTF-8 collation keep only characters of its code page
 *   (others become "?");
 * - datetime keeps 1/300 s (milliseconds ending in 0, 3 or 7), smalldatetime whole minutes;
 * - money and smallmoney keep 4 decimal places.
 */
final class SqlServerValues
{
    /**
     * Null when the server keeps the value exactly (or will refuse it itself), otherwise
     * the reason, for the person who typed it.
     *
     * @param  string  $dataType  As ColumnInfo reports it, e.g. "varchar(10)", "datetime".
     * @param  string|null  $codePage  SqlServerDriver::codePageOf() of the collation; null when no conversion applies.
     */
    public static function check(string $value, string $dataType, ?string $collation, ?string $codePage): ?string
    {
        $type = strtolower((string) preg_replace('/\(.*$/', '', trim($dataType)));

        return match ($type) {
            'char', 'varchar', 'text' => self::checkCodePage($value, $collation, $codePage),
            'datetime' => self::checkDatetime($value),
            'smalldatetime' => self::checkSmalldatetime($value),
            'money', 'smallmoney' => self::checkMoney($value, $type),
            default => null,
        };
    }

    private static function checkCodePage(string $value, ?string $collation, ?string $codePage): ?string
    {
        if ($codePage === null || $value === '' || preg_match('/^[\x00-\x7F]*$/', $value) === 1) {
            return null;
        }

        // iconv refuses a character the code page lacks; a code page it does not know is
        // left to the server.
        $encoded = @iconv('UTF-8', $codePage, $value);

        if ($encoded !== false && @iconv($codePage, 'UTF-8', $encoded) === $value) {
            return null;
        }

        if ($encoded === false && @iconv('UTF-8', $codePage, 'a') === false) {
            return null;
        }

        return sprintf('“%s” cannot be stored in a column with collation %s.', self::shown($value), $collation ?? $codePage);
    }

    private static function checkDatetime(string $value): ?string
    {
        $fraction = self::timeParts($value)['fraction'] ?? null;

        if ($fraction === null) {
            return null;
        }

        $kept = rtrim($fraction, '0');

        if ($kept === '' || (strlen($kept) <= 3 && in_array(substr(str_pad($kept, 3, '0'), -1), ['0', '3', '7'], true))) {
            return null;
        }

        return sprintf('“%s” would be rounded by a datetime column.', self::shown($value));
    }

    private static function checkSmalldatetime(string $value): ?string
    {
        $parts = self::timeParts($value);

        if ($parts === null) {
            return null;
        }

        if ((int) ($parts['seconds'] ?? 0) === 0 && rtrim($parts['fraction'] ?? '', '0') === '') {
            return null;
        }

        return sprintf('“%s” would be rounded by a smalldatetime column.', self::shown($value));
    }

    private static function checkMoney(string $value, string $type): ?string
    {
        if (preg_match('/^\s*[+-]?\d*\.(\d+)\s*$/', $value, $match) !== 1 || strlen(rtrim($match[1], '0')) <= 4) {
            return null;
        }

        return sprintf('“%s” has more than 4 decimal places: a %s column would round it.', self::shown($value), $type);
    }

    /**
     * Seconds and fraction of an ISO date-time ("2024-02-29 13:05:00.003"), null when the
     * text is not one (the server then answers for it).
     *
     * @return array{seconds?: string, fraction?: string}|null
     */
    private static function timeParts(string $value): ?array
    {
        if (preg_match('/^\s*\d{4}-\d{2}-\d{2}(?:[ T]\d{1,2}:\d{2}(?::(\d{2})(?:\.(\d+))?)?)?\s*$/', $value, $match) !== 1) {
            return null;
        }

        return array_filter(['seconds' => $match[1] ?? '', 'fraction' => $match[2] ?? ''], static fn (string $part): bool => $part !== '');
    }

    private static function shown(string $value): string
    {
        return mb_strlen($value) > 60 ? mb_substr($value, 0, 60).'…' : $value;
    }
}
