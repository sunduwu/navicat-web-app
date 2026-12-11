<?php

declare(strict_types=1);

namespace App\Services\Database\Schema;

use App\Data\Database\Schema\ColumnDefinition;
use App\Data\Database\Schema\SchemaWarning;

/**
 * Engine-agnostic warnings for the schema change preview. Destructive ones (data may
 * be lost) must be acknowledged before the change is applied.
 */
final class WarningRules
{
    /** Integer types, smallest first: a move left narrows the column. */
    private const INTEGER_RANKS = [
        'tinyint' => 1, 'smallint' => 2, 'int2' => 2, 'smallserial' => 2, 'mediumint' => 3,
        'int' => 4, 'integer' => 4, 'int4' => 4, 'serial' => 4, 'bigint' => 5, 'int8' => 5, 'bigserial' => 5,
    ];

    /**
     * @param  callable(string): string  $typeFamily  int, decimal, float, text, binary, datetime, bool, json or other.
     * @return list<SchemaWarning>
     */
    public static function for(TableChanges $changes, callable $typeFamily): array
    {
        if ($changes->create) {
            return [];
        }

        $warnings = [];

        foreach ($changes->droppedColumns as $column) {
            $warnings[] = new SchemaWarning('drop_column', sprintf('Column “%s” and all its data will be dropped.', $column->name), true);
        }

        if ($changes->primaryKey !== null && $changes->primaryKey['from'] !== [] && $changes->primaryKey['to'] === []) {
            $warnings[] = new SchemaWarning('drop_primary_key', 'The primary key will be dropped: rows will no longer be identified uniquely.', true);
        }

        foreach ($changes->changedColumns as ['from' => $from, 'to' => $to]) {
            array_push($warnings, ...self::columnWarnings($from, $to, $typeFamily));
        }

        $readded = array_map(static fn ($index): string => $index->name, $changes->addedIndexes);

        foreach ($changes->droppedIndexes as $index) {
            if (! in_array($index->name, $readded, true)) {
                $warnings[] = new SchemaWarning('drop_index', sprintf('Index “%s” will be dropped.', $index->name), false);
            }
        }

        $readdedKeys = array_map(static fn ($key): string => $key->name, $changes->addedForeignKeys);

        foreach ($changes->droppedForeignKeys as $key) {
            if (! in_array($key->name, $readdedKeys, true)) {
                $warnings[] = new SchemaWarning('drop_foreign_key', sprintf('Foreign key “%s” will be dropped.', $key->name), false);
            }
        }

        return $warnings;
    }

    /**
     * @param  callable(string): string  $typeFamily
     * @return list<SchemaWarning>
     */
    private static function columnWarnings(ColumnDefinition $from, ColumnDefinition $to, callable $typeFamily): array
    {
        $warnings = [];
        $fromFamily = $typeFamily($from->type);
        $toFamily = $typeFamily($to->type);

        if (self::normalizeType($from->type) !== self::normalizeType($to->type)) {
            if ($fromFamily !== $toFamily) {
                $warnings[] = new SchemaWarning('type_family', sprintf('Column “%s” changes from %s to %s: values that cannot be converted will fail or be lost.', $to->name, $from->type, $to->type), true);
            } elseif (self::narrows($from->type, $to->type, $fromFamily)) {
                $warnings[] = new SchemaWarning('narrow_type', sprintf('Column “%s” narrows from %s to %s: longer values may be truncated or rejected.', $to->name, $from->type, $to->type), true);
            }
        }

        if ($from->nullable && ! $to->nullable) {
            $warnings[] = new SchemaWarning('not_null', sprintf('Existing NULL values in “%s” will make this fail or be converted, depending on the engine.', $to->name), false);
        }

        return $warnings;
    }

    /**
     * The family of a type name, for engines without special types.
     */
    public static function genericFamily(string $type): string
    {
        $base = self::baseName($type);

        return match (true) {
            isset(self::INTEGER_RANKS[$base]) => 'int',
            in_array($base, ['decimal', 'numeric', 'dec', 'money', 'fixed'], true) => 'decimal',
            in_array($base, ['float', 'double', 'double precision', 'real', 'float4', 'float8'], true) => 'float',
            in_array($base, ['char', 'varchar', 'character', 'character varying', 'text', 'tinytext', 'mediumtext', 'longtext', 'nchar', 'nvarchar', 'citext', 'enum', 'set', 'string', 'clob', 'bpchar'], true) => 'text',
            in_array($base, ['binary', 'varbinary', 'blob', 'tinyblob', 'mediumblob', 'longblob', 'bytea'], true) => 'binary',
            in_array($base, ['date', 'time', 'datetime', 'timestamp', 'year', 'timestamptz', 'timetz', 'timestamp with time zone', 'timestamp without time zone', 'time with time zone', 'time without time zone'], true) => 'datetime',
            in_array($base, ['bool', 'boolean', 'bit'], true) => 'bool',
            in_array($base, ['json', 'jsonb'], true) => 'json',
            default => 'other',
        };
    }

    private static function narrows(string $from, string $to, string $family): bool
    {
        if ($family === 'int') {
            return (self::INTEGER_RANKS[self::baseName($to)] ?? 0) < (self::INTEGER_RANKS[self::baseName($from)] ?? 0);
        }

        $fromSize = self::size($from);
        $toSize = self::size($to);

        if ($toSize === null) {
            return false;
        }

        // varchar(n) from an unbounded text type narrows it.
        if ($fromSize === null) {
            return true;
        }

        return $toSize[0] < $fromSize[0] || $toSize[1] < $fromSize[1];
    }

    /**
     * @return array{int, int}|null [length or precision, scale]
     */
    private static function size(string $type): ?array
    {
        if (preg_match('/\(\s*(\d+)\s*(?:,\s*(\d+)\s*)?\)/', $type, $match) !== 1) {
            return null;
        }

        return [(int) $match[1], isset($match[2]) ? (int) $match[2] : 0];
    }

    private static function baseName(string $type): string
    {
        $name = strtolower(trim((string) preg_replace('/\(.*$/s', '', $type)));
        $name = (string) preg_replace('/\s+(unsigned|zerofill|signed)\b.*$/', '', $name);

        return trim((string) preg_replace('/\s+/', ' ', $name));
    }

    private static function normalizeType(string $type): string
    {
        return strtolower((string) preg_replace('/\s+/', '', $type));
    }
}
