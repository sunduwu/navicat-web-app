<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers\Oracle;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\BinaryValue;
use App\Drivers\Oracle\OracleSql;
use PHPUnit\Framework\TestCase;

final class OracleSqlTest extends TestCase
{
    public function test_a_page_is_offset_then_fetch_next(): void
    {
        $this->assertSame(
            ['SELECT "A" FROM "HR"."EMP" ORDER BY "A" ASC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY', [40, 21]],
            OracleSql::paged('SELECT "A" FROM "HR"."EMP"', ' ORDER BY "A" ASC', 21, 40),
        );
    }

    public function test_an_unsorted_page_has_no_order_by(): void
    {
        // Views have no ROWID; Oracle pages without ORDER BY (in the server's order).
        $this->assertSame(['SELECT * FROM v OFFSET ? ROWS FETCH NEXT ? ROWS ONLY', [0, 51]], OracleSql::paged('SELECT * FROM v', '', 51, 0));
    }

    public function test_matches_are_case_insensitive_and_escape_wildcards_with_the_shared_escape(): void
    {
        $this->assertSame("UPPER(TO_CHAR(\"NAME\")) LIKE UPPER(?) ESCAPE '!'", OracleSql::like('TO_CHAR("NAME")'));
        $this->assertSame("UPPER(TO_CHAR(\"NAME\")) NOT LIKE UPPER(?) ESCAPE '!'", OracleSql::like('TO_CHAR("NAME")', true));
        $this->assertSame('TO_CHAR("NAME")', OracleSql::text('"NAME"'));
    }

    public function test_empty_means_null_on_oracle(): void
    {
        $this->assertSame('TO_CHAR("A") IS NULL', OracleSql::emptyCondition('TO_CHAR("A")', false));
        $this->assertSame('TO_CHAR("A") IS NOT NULL', OracleSql::emptyCondition('TO_CHAR("A")', true));
    }

    public function test_compared_columns(): void
    {
        $this->assertSame('"A"', OracleSql::compared('"A"', 'VARCHAR2(20 CHAR)'));
        $this->assertSame('"D"', OracleSql::compared('"D"', 'DATE'));
        $this->assertSame('DBMS_LOB.SUBSTR("DOC", 1000, 1)', OracleSql::compared('"DOC"', 'CLOB'));
        $this->assertSame('DBMS_LOB.SUBSTR("DOC", 1000, 1)', OracleSql::compared('"DOC"', 'NCLOB'));

        foreach (['BLOB', 'LONG', 'LONG RAW', 'BFILE', 'XMLTYPE', 'SDO_GEOMETRY'] as $type) {
            $this->assertSame('NULL', OracleSql::compared('"X"', $type), $type);
        }
    }

    public function test_values_of_unsupported_types_are_shown_as_a_marker_not_read(): void
    {
        $this->assertSame('"A"', OracleSql::selected('"A"', 'NUMBER(10,2)'));
        $this->assertSame('"I"', OracleSql::selected('"I"', 'INTERVAL DAY(2) TO SECOND(6)'));
        $this->assertSame(
            "CASE WHEN \"G\" IS NULL THEN NULL ELSE '(SDO_GEOMETRY value not shown)' END AS \"G\"",
            OracleSql::selected('"G"', 'SDO_GEOMETRY'),
        );
    }

    public function test_tables_are_schema_qualified(): void
    {
        $quote = static fn (string $name): string => '"'.str_replace('"', '""', $name).'"';

        $this->assertSame('"HR"."Emp"', OracleSql::qualified(new TableReference('Emp', 'HR', 'ORCLPDB1'), 'SCOTT', $quote));
        $this->assertSame('"SCOTT"."EMP"', OracleSql::qualified(new TableReference('EMP'), 'SCOTT', $quote));
    }

    public function test_a_clob_is_text_up_to_the_cap(): void
    {
        $this->assertSame('héllo', OracleSql::lob(self::stream('héllo'), 'clob', 16));
    }

    public function test_a_clob_longer_than_the_cap_comes_back_cut_and_marked(): void
    {
        $value = OracleSql::lob(self::stream(str_repeat('a', 40)), 'clob', 16);

        $this->assertInstanceOf(BinaryValue::class, $value);
        $this->assertSame(40, $value->sizeBytes);
        $this->assertTrue($value->jsonSerialize()['truncated']);
    }

    public function test_a_blob_keeps_only_its_preview_and_its_size(): void
    {
        $value = OracleSql::lob(self::stream(str_repeat("\x00\xff", 1000)), 'blob', 16);

        $this->assertInstanceOf(BinaryValue::class, $value);
        $this->assertSame(2000, $value->sizeBytes);
        $this->assertSame(BinaryValue::PREVIEW_BYTES, strlen($value->preview));
    }

    public function test_a_huge_lob_is_counted_only_up_to_a_limit(): void
    {
        $value = OracleSql::lob(self::stream(str_repeat('x', 5000)), 'blob', 16, 1000);

        $this->assertInstanceOf(BinaryValue::class, $value);
        $this->assertSame(1000, $value->sizeBytes, 'Reading stops at the limit: the size shown is a lower bound.');
    }

    /**
     * @return resource
     */
    private static function stream(string $bytes)
    {
        $stream = fopen('php://memory', 'r+b');
        self::assertIsResource($stream);
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }
}
