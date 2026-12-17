<?php

declare(strict_types=1);

namespace Tests\Unit\Import\Readers;

use App\Enums\ExportEncoding;
use App\Services\Import\Readers\CsvReader;

class CsvReaderTest extends ReaderTestCase
{
    public function test_quotes_and_line_breaks(): void
    {
        $this->assertSame(
            [['1', 'A "B", c'], ["two\r\nlines", 'x'], ['3', 'end']],
            $this->values(new CsvReader, "id,name\r\n1,\"A \"\"B\"\", c\"\r\n\"two\r\nlines\",x\r\n3,end"),
        );
    }

    public function test_the_position_is_the_line_a_record_starts_on(): void
    {
        $records = $this->records(new CsvReader, "a,b\n1,\"x\n\ny\"\n\n2,z\n");

        $this->assertSame([2, 6], [$records[0]->position, $records[1]->position]);
        $this->assertCount(2, $records);
    }

    public function test_line_ends(): void
    {
        foreach (["\n", "\r\n", "\r"] as $end) {
            $this->assertSame([['1', '2'], ['3', '4']], $this->values(new CsvReader, "a,b{$end}1,2{$end}3,4{$end}"));
        }
    }

    public function test_an_unquoted_null_text_is_null(): void
    {
        $this->assertSame([[null, '', null]], $this->values(new CsvReader, "a,b,c\n,\"\",\n"));
        $this->assertSame([[null, '\N', '']], $this->values(new CsvReader(nullText: '\N'), "a,b,c\n\\N,\"\\N\",\n"));
    }

    public function test_delimiters(): void
    {
        $this->assertSame([['1,5', 'x;y']], $this->values(new CsvReader(delimiter: ';'), "a;b\n1,5;\"x;y\"\n"));
        $this->assertSame([['1', '2']], $this->values(new CsvReader(delimiter: "\t"), "a\tb\n1\t2\n"));
    }

    public function test_formula_protection_is_undone_only_when_asked(): void
    {
        $file = "a,b\n\"'=1+1\",'abc\n";

        $this->assertSame([["'=1+1", "'abc"]], $this->values(new CsvReader, $file));
        $this->assertSame([['=1+1', "'abc"]], $this->values(new CsvReader(undoFormulaProtection: true), $file));
    }

    public function test_bad_rows_do_not_stop_the_next_ones(): void
    {
        $records = $this->records(new CsvReader, "a,b\n1,2,3\nx\xFF,y\n4\n\"5\"6,7\n8,9\n");

        $this->assertSame(
            ['The row has 3 fields, but the file has 2 columns.', 'The row is not valid UTF-8 text.', 'The row has 1 field, but the file has 2 columns.', 'There is text after a closing quote.', null],
            array_map(static fn ($record) => $record->error, $records),
        );
        $this->assertSame(['a' => '8', 'b' => '9'], $records[4]->values);
        $this->assertSame(['a' => '1', 'b' => '2'], $records[0]->values);
    }

    public function test_names_of_the_fields(): void
    {
        $reader = new CsvReader;
        $reader->open($this->file("id,id,,id_2\n"));
        $this->assertSame(['id', 'id_3', 'column3', 'id_2'], $reader->fields());
        $reader->close();

        $reader = new CsvReader(header: false);
        $reader->open($this->file("1,2\n3,4\n"));
        $this->assertSame(['column1', 'column2'], $reader->fields());
        $this->assertCount(2, iterator_to_array($reader->records(), false));
        $reader->close();
    }

    public function test_a_broken_file_is_refused(): void
    {
        $this->assertStringContainsString('line 3', $this->failure(new CsvReader, "a,b\n1,2\n3,\"open\n4,5\n")->getMessage());
        $this->assertSame('invalid_file', $this->failure(new CsvReader, "a,b\n\"x\n")->errorCode);
        $this->assertSame('empty_file', $this->failure(new CsvReader, '')->errorCode);
        $this->assertSame('empty_file', $this->failure(new CsvReader, "\r\n\r\n")->errorCode);
        $this->assertSame('too_many_columns', $this->failure(new CsvReader, str_repeat(',', 1000)."\n")->errorCode);
        $this->assertSame('row_too_large', $this->failure(new CsvReader, "a\n\"".str_repeat('x', 16777300)."\"\n1\n")->errorCode);
    }

    public function test_blocks_may_end_anywhere(): void
    {
        $text = "a;b\r\n\"x;\"\"1\"\"\r\n\";é\r\n\r\n;\"\"\r\n5;6";
        $expected = $this->values(new CsvReader(delimiter: ';'), $text);
        $this->assertSame([["x;\"1\"\r\n", 'é'], [null, ''], ['5', '6']], $expected);

        for ($block = 1; $block <= strlen($text); $block++) {
            $this->assertSame($expected, $this->values(new CsvReader(delimiter: ';', blockBytes: $block), $text), "block $block");
        }
    }

    public function test_encodings(): void
    {
        $this->assertSame([['é']], $this->values(new CsvReader(encoding: ExportEncoding::Windows1252), "a\n\xE9\n"));
        $this->assertSame('The row is not valid Windows-1252 text.', $this->records(new CsvReader(encoding: ExportEncoding::Windows1252), "a\n\x81\n")[0]->error);
    }

    public function test_memory_stays_flat(): void
    {
        $this->assertMemoryStaysFlat(new CsvReader, $this->bigFile(static fn (int $i): string => "$i,\"name $i\",".str_repeat('x', 100)."\r\n", "a,b,c\r\n"), 200000);
    }
}
