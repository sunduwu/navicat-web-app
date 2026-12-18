<?php

declare(strict_types=1);

namespace Tests\Unit\Export\Writers;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\RawBytes;
use App\Services\Export\Writers\SqlWriter;

final class SqlWriterTest extends WriterTestCase
{
    private function writer(bool $goBatches = false): SqlWriter
    {
        return new SqlWriter(
            static fn (bool|int|float|string|RawBytes|null $value, ExportColumn $column): string => is_string($value) ? "'".$value."'" : (string) json_encode($value),
            static fn (string $name): string => '"'.str_replace('"', '""', $name).'"',
            $goBatches,
        );
    }

    public function test_batches_end_with_go(): void
    {
        $writer = $this->writer(goBatches: true);
        $writer->open($this->path);
        $writer->writeStatements(['CREATE TABLE t (a int)', 'SELECT 1 -- note']);
        $writer->insertInto('t');
        $writer->startTable('t', [new ExportColumn('a')]);

        foreach (range(1, 101) as $n) {
            $writer->row([$n]);
        }

        $writer->endTable();
        $writer->close();
        $sql = (string) file_get_contents($this->path);

        $this->assertStringStartsWith("CREATE TABLE t (a int);\nGO\nSELECT 1 -- note\n;\nGO\nINSERT INTO t (\"a\") VALUES\n(1),", $sql);
        $this->assertStringContainsString("(100);\nGO\nINSERT INTO t", $sql);
        $this->assertStringEndsWith("(101);\nGO\n", $sql);
    }

    public function test_identity_values_are_switched_on_around_the_rows_that_have_them(): void
    {
        $writer = $this->writer(goBatches: true);
        $writer->open($this->path);
        $identity = ['column' => 'id', 'on' => 'SET IDENTITY_INSERT t ON', 'off' => 'SET IDENTITY_INSERT t OFF'];

        foreach ([['id', 'a'], ['a']] as $names) {
            $writer->insertInto('t', identityInsert: $identity);
            $writer->startTable('t', array_map(static fn (string $name): ExportColumn => new ExportColumn($name), $names));
            $writer->row(array_fill(0, count($names), 1));
            $writer->endTable();
        }

        $writer->close();
        $this->assertSame(
            "SET IDENTITY_INSERT t ON;\nGO\nINSERT INTO t (\"id\", \"a\") VALUES\n(1, 1);\nGO\nSET IDENTITY_INSERT t OFF;\nGO\n"
            ."INSERT INTO t (\"a\") VALUES\n(1);\nGO\n",
            file_get_contents($this->path),
            'Only a table whose rows have the identity column switches it on.',
        );
    }

    public function test_inserts_hold_a_hundred_rows(): void
    {
        $writer = $this->writer();
        $writer->insertInto('"a""b"');
        $sql = $this->write($writer, ['id', 'x"y'], array_map(static fn (int $id): array => [$id, null], range(1, 101)));

        $this->assertSame(2, substr_count($sql, 'INSERT INTO "a""b" ("id", "x""y") VALUES'));
        $this->assertStringContainsString("(100, null);\nINSERT", $sql);
        $this->assertStringEndsWith("VALUES\n(101, null);\n", $sql);
    }

    public function test_long_statements_hold_fewer_rows(): void
    {
        $writer = $this->writer();
        $writer->insertInto('t');
        $sql = $this->write($writer, ['a'], array_fill(0, 5, [str_repeat('x', 400000)]));

        $this->assertSame(5, substr_count($sql, 'INSERT INTO'));
    }

    /**
     * A server with max_allowed_packet = 1M, as XAMPP has, must take every statement.
     */
    public function test_statements_stay_under_a_small_packet_limit(): void
    {
        $writer = $this->writer();
        $writer->insertInto('t');
        $sql = $this->write($writer, array_map(static fn (int $n): string => 'column_'.$n, range(1, 50)), array_fill(0, 300, [...array_fill(0, 49, 1), str_repeat('é', 6000)]));

        $this->assertLessThanOrEqual(524288, max(array_map('strlen', explode(";\n", $sql))));
        $this->assertGreaterThan(400000, strlen(explode(";\n", $sql)[0]));
    }

    public function test_no_rows_write_no_insert(): void
    {
        $writer = $this->writer();
        $writer->insertInto('t');

        $this->assertSame('', $this->write($writer, ['a'], []));
    }

    public function test_identity_is_overridden_for_the_next_table_only(): void
    {
        $writer = $this->writer();
        $writer->open($this->path);

        foreach ([true, false] as $override) {
            $writer->insertInto('t', $override);
            $writer->startTable('t', [new ExportColumn('a')]);
            $writer->row([1]);
            $writer->endTable();
        }

        $writer->close();
        $this->assertSame("INSERT INTO t (\"a\") OVERRIDING SYSTEM VALUE VALUES\n(1);\nINSERT INTO t (\"a\") VALUES\n(1);\n", file_get_contents($this->path));
    }

    public function test_comments_and_statements_cannot_run_into_each_other(): void
    {
        $writer = $this->writer();
        $writer->open($this->path);
        $writer->writeComment("one\r\nDROP TABLE x;\u{2028}two");
        $writer->writeStatements(['CREATE TABLE a (b int) -- the end', 'SELECT 1']);
        $writer->close();

        $this->assertSame("-- one DROP TABLE x; two\nCREATE TABLE a (b int) -- the end\n;\nSELECT 1;\n", file_get_contents($this->path));
    }
}
