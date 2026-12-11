<?php

declare(strict_types=1);

namespace App\Drivers\Pdo;

use App\Data\Database\Query\BinaryValue;

/**
 * Converts raw PDO cell values into JSON-safe values for QueryResult:
 * - non-finite floats become strings ("NaN", "INF");
 * - streams (PostgreSQL bytea, LOBs) and non-UTF-8 strings become BinaryValue;
 * - values of binary column types become BinaryValue even when they are valid UTF-8;
 * - integers beyond PHP_INT_MAX stay strings exactly as the driver returned them.
 */
final class PdoValueConverter
{
    private const BINARY_TYPE_MARKERS = ['blob', 'binary', 'bytea', 'varbinary', 'geometry', 'point', 'polygon', 'linestring'];

    /**
     * @param  list<mixed>  $row
     * @param  list<string|null>  $nativeTypes
     * @return list<scalar|BinaryValue|null>
     */
    public function convertRow(array $row, array $nativeTypes): array
    {
        $converted = [];

        foreach ($row as $index => $value) {
            $converted[] = $this->convert($value, $nativeTypes[$index] ?? null);
        }

        return $converted;
    }

    public function convert(mixed $value, ?string $nativeType = null): bool|int|float|string|BinaryValue|null
    {
        if ($value === null || is_bool($value) || is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return is_finite($value) ? $value : (string) $value;
        }

        if (is_resource($value)) {
            $bytes = stream_get_contents($value);

            return BinaryValue::fromBytes($bytes === false ? '' : $bytes);
        }

        if (! is_string($value)) {
            // PDO only yields scalars, null and streams; anything else is described.
            return get_debug_type($value);
        }

        if (self::isBinaryType($nativeType) || ! mb_check_encoding($value, 'UTF-8')) {
            return BinaryValue::fromBytes($value);
        }

        return $value;
    }

    /**
     * Whether a column or result type holds bytes (shown as binary, not edited as text).
     */
    public static function isBinaryType(?string $nativeType): bool
    {
        if ($nativeType === null) {
            return false;
        }

        $nativeType = strtolower($nativeType);

        foreach (self::BINARY_TYPE_MARKERS as $marker) {
            if (str_contains($nativeType, $marker)) {
                return true;
            }
        }

        return false;
    }
}
