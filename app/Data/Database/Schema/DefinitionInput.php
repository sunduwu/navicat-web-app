<?php

declare(strict_types=1);

namespace App\Data\Database\Schema;

use App\Exceptions\Database\SchemaChangeRejectedException;

/**
 * Strict readers for the arrays the table designer sends (the request is validated
 * first; these guard the shapes the data classes rely on).
 *
 * @internal
 */
final class DefinitionInput
{
    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws SchemaChangeRejectedException
     */
    public static function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        if (! is_string($value)) {
            throw self::invalid($key);
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws SchemaChangeRejectedException
     */
    public static function nullableString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        if ($value !== null && ! is_string($value)) {
            throw self::invalid($key);
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws SchemaChangeRejectedException
     */
    public static function bool(array $data, string $key): bool
    {
        $value = $data[$key] ?? false;

        if (! is_bool($value)) {
            throw self::invalid($key);
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<string>
     *
     * @throws SchemaChangeRejectedException
     */
    public static function strings(array $data, string $key): array
    {
        $value = $data[$key] ?? [];

        if (! is_array($value) || ! array_is_list($value)) {
            throw self::invalid($key);
        }

        foreach ($value as $item) {
            if (! is_string($item)) {
                throw self::invalid($key);
            }
        }

        /** @var list<string> $value */
        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<array<array-key, mixed>>
     *
     * @throws SchemaChangeRejectedException
     */
    public static function arrays(array $data, string $key): array
    {
        $value = $data[$key] ?? [];

        if (! is_array($value) || ! array_is_list($value)) {
            throw self::invalid($key);
        }

        foreach ($value as $item) {
            if (! is_array($item)) {
                throw self::invalid($key);
            }
        }

        /** @var list<array<array-key, mixed>> $value */
        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     *
     * @throws SchemaChangeRejectedException
     */
    public static function array(array $data, string $key): array
    {
        $value = $data[$key] ?? [];

        if (! is_array($value)) {
            throw self::invalid($key);
        }

        return $value;
    }

    public static function invalid(string $key): SchemaChangeRejectedException
    {
        return new SchemaChangeRejectedException(sprintf('The table definition is malformed (“%s”).', $key), 'invalid_definition');
    }
}
