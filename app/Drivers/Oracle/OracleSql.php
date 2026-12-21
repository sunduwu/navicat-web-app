<?php

declare(strict_types=1);

namespace App\Drivers\Oracle;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\BinaryValue;
use Closure;

/**
 * The Oracle pieces of the data tab's SQL (Phase 8C, spec §6): paging, text matching and
 * how columns are read and compared. The SELECT itself is AbstractPdoDriver's.
 */
final class OracleSql
{
    /** A CLOB value longer than this is not read whole (shown as a cut, read-only value). */
    public const LOB_TEXT_CAP = 1_048_576;

    /** Characters of a CLOB that filters and the search look at (4 bytes each fits VARCHAR2(4000)). */
    private const LOB_COMPARED_CHARS = 1000;

    /** Bytes read through LOB streams (OCI round trips: 1 MiB each). */
    private const LOB_CHUNK = 1_048_576;

    /** A LOB is counted up to this many bytes; past it the size shown is a lower bound. */
    public const LOB_COUNT_LIMIT = 16_777_216;

    /** Types a WHERE clause cannot compare: they never match a filter or the search. */
    private const NOT_COMPARABLE = ['BLOB', 'LONG', 'LONG RAW', 'BFILE'];

    /**
     * @return array{string, list<int>}
     */
    public static function paged(string $query, string $order, int $limit, int $offset): array
    {
        return [$query.$order.' OFFSET ? ROWS FETCH NEXT ? ROWS ONLY', [$offset, $limit]];
    }

    /**
     * A case-insensitive LIKE; "!" escapes the wildcards (the base driver's escaping).
     */
    public static function like(string $textExpression, bool $negate = false): string
    {
        return 'UPPER('.$textExpression.')'.($negate ? ' NOT LIKE ' : ' LIKE ')."UPPER(?) ESCAPE '!'";
    }

    public static function text(string $expression): string
    {
        return 'TO_CHAR('.$expression.')';
    }

    /**
     * Oracle stores '' as NULL, so "is empty" is "has no value".
     */
    public static function emptyCondition(string $textExpression, bool $negate): string
    {
        return $textExpression.($negate ? ' IS NOT NULL' : ' IS NULL');
    }

    /**
     * A column where a filter or the search compares it with the user's text.
     */
    public static function compared(string $quotedColumn, string $dataType): string
    {
        $base = OracleValues::baseType($dataType);

        return match (true) {
            $base === 'CLOB', $base === 'NCLOB' => sprintf('DBMS_LOB.SUBSTR(%s, %d, 1)', $quotedColumn, self::LOB_COMPARED_CHARS),
            in_array($base, self::NOT_COMPARABLE, true), OracleValues::readOnlyReason($dataType, false) === 'unsupported type' => 'NULL',
            default => $quotedColumn,
        };
    }

    /**
     * How a column is read in the data tab. Values pdo_oci cannot fetch (object types,
     * XMLTYPE, BFILE…) are shown as a marker naming the type, never as a value.
     */
    public static function selected(string $quotedColumn, string $dataType): string
    {
        $base = OracleValues::baseType($dataType);

        if (in_array($base, ['BLOB', 'LONG', 'LONG RAW'], true) || OracleValues::readOnlyReason($dataType, false) !== 'unsupported type') {
            return $quotedColumn;
        }

        $marker = '('.preg_replace('/[^A-Z0-9_$#. ]/', '', $base).' value not shown)';

        return sprintf("CASE WHEN %s IS NULL THEN NULL ELSE '%s' END AS %s", $quotedColumn, $marker, $quotedColumn);
    }

    /**
     * @param  Closure(string): string  $quote
     */
    public static function qualified(TableReference $table, string $currentSchema, Closure $quote): string
    {
        return $quote($table->schema ?? $currentSchema).'.'.$quote($table->name);
    }

    /**
     * A LOB stream as a cell: CLOB text up to $cap bytes; a longer CLOB, or any BLOB, as a
     * binary value of its size with a preview. Memory stays bounded by $cap, and the
     * stream is read at most to $countLimit bytes (the size of a larger LOB is then a lower
     * bound): a page of large BLOBs does not pull every byte over the network.
     *
     * @param  resource  $stream
     */
    public static function lob($stream, ?string $nativeType, int $cap = self::LOB_TEXT_CAP, int $countLimit = self::LOB_COUNT_LIMIT): string|BinaryValue
    {
        $text = in_array($nativeType, ['clob', 'nclob'], true);
        stream_set_chunk_size($stream, self::LOB_CHUNK);
        $head = (string) stream_get_contents($stream, $text ? $cap + 1 : BinaryValue::PREVIEW_BYTES);
        $size = strlen($head);

        if ($text && $size <= $cap && mb_check_encoding($head, 'UTF-8')) {
            return $head;
        }

        while ($size < $countLimit && ! feof($stream)) {
            $chunk = fread($stream, max(1, min(self::LOB_CHUNK, $countLimit - $size)));

            if ($chunk === false || $chunk === '') {
                break;
            }

            $size += strlen($chunk);
        }

        return new BinaryValue($size, substr($head, 0, BinaryValue::PREVIEW_BYTES));
    }
}
