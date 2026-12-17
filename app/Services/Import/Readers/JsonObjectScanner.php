<?php

declare(strict_types=1);

namespace App\Services\Import\Readers;

use App\Data\Import\ImportLimits;
use App\Exceptions\Import\ImportFailedException;

/**
 * The members of one JSON object, with numbers as they are written: json_decode() would
 * round them. A nested object or array is kept as its JSON text.
 */
final class JsonObjectScanner
{
    private const BLANKS = " \t\r\n";

    /**
     * Where the object or array that starts at `$at` ends (the offset after its last
     * bracket); null when the text ends first.
     */
    public static function end(string $text, int $at): ?int
    {
        $length = strlen($text);
        $depth = 0;

        while ($at < $length) {
            $at += strcspn($text, '"{}[]', $at);

            if ($at >= $length) {
                return null;
            }

            if ($text[$at] === '"') {
                $end = self::stringEnd($text, $at);

                if ($end === null) {
                    return null;
                }

                $at = $end;

                continue;
            }

            $depth += $text[$at] === '{' || $text[$at] === '[' ? 1 : -1;
            $at++;

            if ($depth === 0) {
                return $at;
            }
        }

        return null;
    }

    /**
     * @param  string  $json  Starts with "{".
     * @return array{values: array<array-key, string|bool|null>, repeated: string|null}|null Null when it is not a valid object.
     *
     * @throws ImportFailedException
     */
    public static function members(string $json): ?array
    {
        $values = [];
        $repeated = null;
        $at = 1;

        if (self::next($json, $at) === '}') {
            return $at + 1 === strlen($json) ? ['values' => [], 'repeated' => null] : null;
        }

        while (true) {
            $name = self::string($json, $at);

            if ($name === null || self::next($json, $at) !== ':') {
                return null;
            }

            $at++;
            self::next($json, $at);
            $value = self::value($json, $at);

            if ($value === null) {
                return null;
            }

            if (array_key_exists($name, $values)) {
                $repeated ??= $name;
            }

            $values[$name] = $value[0];

            if (count($values) > ImportLimits::MAX_COLUMNS) {
                throw new ImportFailedException('too_many_columns', sprintf('A row of the file has more than %d fields.', ImportLimits::MAX_COLUMNS));
            }

            $next = self::next($json, $at);
            $at++;

            if ($next === '}') {
                return $at === strlen($json) ? ['values' => $values, 'repeated' => $repeated] : null;
            }

            if ($next !== ',') {
                return null;
            }

            self::next($json, $at);
        }
    }

    /** Move past blanks; the character found there, or '' at the end. */
    private static function next(string $json, int &$at): string
    {
        $at = min($at, strlen($json));
        $at += strspn($json, self::BLANKS, $at);

        return $json[$at] ?? '';
    }

    /**
     * @return array{string|bool|null}|null The value, wrapped; null when there is none.
     */
    private static function value(string $json, int &$at): ?array
    {
        $first = $json[$at] ?? '';

        if ($first === '"') {
            $text = self::string($json, $at);

            return $text === null ? null : [$text];
        }

        if ($first === '{' || $first === '[') {
            $end = self::end($json, $at);
            $nested = $end === null ? '' : substr($json, $at, $end - $at);

            if ($end === null || json_decode($nested) === null) {
                return null;
            }

            $at = $end;

            return [$nested];
        }

        if (preg_match('/\G(?:true|false|null|-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?)(?![\w.+-])/', $json, $match, 0, $at) !== 1) {
            return null;
        }

        $at += strlen($match[0]);

        return [match ($match[0]) {
            'true' => true,
            'false' => false,
            'null' => null,
            default => $match[0],
        }];
    }

    private static function string(string $json, int &$at): ?string
    {
        $end = ($json[$at] ?? '') === '"' ? self::stringEnd($json, $at) : null;

        if ($end === null) {
            return null;
        }

        $text = json_decode(substr($json, $at, $end - $at));
        $at = $end;

        return is_string($text) ? $text : null;
    }

    private static function stringEnd(string $text, int $at): ?int
    {
        $length = strlen($text);
        $at++;

        while ($at < $length) {
            $at += strcspn($text, '"\\', $at);

            if (($text[$at] ?? '') === '"') {
                return $at + 1;
            }

            $at += 2;
        }

        return null;
    }
}
