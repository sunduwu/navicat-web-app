<?php

declare(strict_types=1);

namespace App\Drivers\Oracle;

use App\Data\Database\Records\DataColumn;

/**
 * Oracle value rules that need no server (Phase 8C, spec §6): the session's date masks,
 * how values are written back, which types stay read-only, and literals.
 */
final class OracleValues
{
    public const DATE_MASK = 'YYYY-MM-DD HH24:MI:SS';

    public const TIMESTAMP_MASK = 'YYYY-MM-DD HH24:MI:SS.FF6';

    public const TIMESTAMP_TZ_MASK = 'YYYY-MM-DD HH24:MI:SS.FF6 TZH:TZM';

    /** Run once per connection: dates and numbers read and written as ISO text. */
    public const SESSION_NLS = "ALTER SESSION SET NLS_DATE_FORMAT = 'YYYY-MM-DD HH24:MI:SS'"
        ." NLS_TIMESTAMP_FORMAT = 'YYYY-MM-DD HH24:MI:SS.FF6'"
        ." NLS_TIMESTAMP_TZ_FORMAT = 'YYYY-MM-DD HH24:MI:SS.FF6 TZH:TZM'"
        ." NLS_NUMERIC_CHARACTERS = '.,'";

    public const EMPTY_STRING_PROBLEM = 'Oracle stores an empty string as NULL.';

    private const WRITABLE = [
        'NUMBER', 'FLOAT', 'BINARY_FLOAT', 'BINARY_DOUBLE', 'INTEGER', 'INT', 'SMALLINT', 'DECIMAL', 'NUMERIC', 'REAL', 'DOUBLE PRECISION',
        'VARCHAR2', 'NVARCHAR2', 'VARCHAR', 'CHAR', 'NCHAR', 'CLOB', 'NCLOB', 'BLOB', 'RAW', 'DATE', 'TIMESTAMP',
    ];

    private const CHARACTER = ['VARCHAR2', 'NVARCHAR2', 'VARCHAR', 'CHAR', 'NCHAR', 'CLOB', 'NCLOB'];

    /**
     * The type name without its size: "TIMESTAMP(6) WITH TIME ZONE" → "TIMESTAMP WITH TIME ZONE".
     */
    public static function baseType(string $dataType): string
    {
        return strtoupper(trim((string) preg_replace(['/\(\s*[^)]*\)/', '/\s+/'], ['', ' '], $dataType)));
    }

    /**
     * Why a column cannot be edited in the grid, or null when it can.
     */
    public static function readOnlyReason(string $dataType, bool $identityAlways): ?string
    {
        if ($identityAlways) {
            return 'identity';
        }

        $base = self::baseType($dataType);

        if (in_array($base, self::WRITABLE, true) || str_starts_with($base, 'TIMESTAMP ')) {
            return null;
        }

        return match (true) {
            $base === 'LONG', $base === 'LONG RAW' => 'LONG type',
            str_starts_with($base, 'INTERVAL ') => 'interval',
            $base === 'ROWID', $base === 'UROWID' => 'row address',
            default => 'unsupported type',
        };
    }

    /**
     * The SQL that turns a bound text value into the column's type.
     */
    public static function writeExpression(string $dataType, string $placeholder): string
    {
        $base = self::baseType($dataType);

        return match (true) {
            $base === 'DATE' => sprintf("TO_DATE(%s, '%s')", $placeholder, self::DATE_MASK),
            $base === 'TIMESTAMP WITH TIME ZONE' => sprintf("TO_TIMESTAMP_TZ(%s, '%s')", $placeholder, self::TIMESTAMP_TZ_MASK),
            $base === 'TIMESTAMP', $base === 'TIMESTAMP WITH LOCAL TIME ZONE' => sprintf("TO_TIMESTAMP(%s, '%s')", $placeholder, self::TIMESTAMP_MASK),
            default => $placeholder,
        };
    }

    /**
     * An edit that would write '' to a character column: Oracle keeps NULL instead.
     */
    public static function emptyStringProblem(DataColumn $column, string $value): ?string
    {
        return $value === '' && in_array(self::baseType($column->dataType), self::CHARACTER, true) ? self::EMPTY_STRING_PROBLEM : null;
    }

    /**
     * A CLOB read as text: pdo_oci gives LOBs as streams. At most $cap bytes are read.
     */
    public static function lobText(mixed $value, int $cap): ?string
    {
        if (is_resource($value)) {
            $text = stream_get_contents($value, $cap);

            return $text === false ? null : $text;
        }

        return is_string($value) ? substr($value, 0, $cap) : null;
    }

    public static function literal(bool|int|float|string|null $value): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $value ? '1' : '0',
            is_int($value) => (string) $value,
            is_float($value) && is_finite($value) => var_export($value, true),
            default => "'".str_replace("'", "''", (string) $value)."'",
        };
    }
}
