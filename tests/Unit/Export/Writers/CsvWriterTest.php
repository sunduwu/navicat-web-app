<?php

declare(strict_types=1);

namespace Tests\Unit\Export\Writers;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\RawBytes;
use App\Enums\ExportEncoding;
use App\Services\Export\Writers\CsvWriter;

final class CsvWriterTest extends WriterTestCase
{
    public function test_quotes_and_ends_lines_as_rfc_4180(): void
    {
        $this->assertSame(
            "id,name\r\n1,\"A \"\"B\"\", c\"\r\n2,\"two\nlines\"\r\n",
            $this->write(new CsvWriter, ['id', 'name'], [[1, 'A "B", c'], [2, "two\nlines"]]),
        );
    }

    public function test_null_and_empty_text_stay_apart(): void
    {
        $this->assertSame("a,b\r\n,\"\"\r\n", $this->write(new CsvWriter, ['a', 'b'], [[null, '']]));
        $this->assertSame("a,b,c\r\n\\N,,\"\\N\"\r\n", $this->write(new CsvWriter(nullText: '\N'), ['a', 'b', 'c'], [[null, '', '\N']]));
        // A line of one empty field would read as a blank line.
        $this->assertSame("a\r\n\"\"\r\n", $this->write(new CsvWriter(nullText: '\N'), ['a'], [['']]));
    }

    public function test_delimiter_and_header_options(): void
    {
        $this->assertSame("\"a;b\";c,d\r\n", $this->write(new CsvWriter(delimiter: ';', header: false), ['x', 'y'], [['a;b', 'c,d']]));
    }

    public function test_formula_protection(): void
    {
        $columns = ['text', new ExportColumn('amount', 'numeric', numeric: true)];
        $rows = [['=1+1', -5], ['-5', '-5.20'], ["\tx", '=1']];

        $this->assertSame(
            "text,amount\r\n\"'=1+1\",-5\r\n\"'-5\",-5.20\r\n\"'\tx\",\"'=1\"\r\n",
            $this->write(new CsvWriter, $columns, $rows),
        );
        $this->assertSame(
            "text,amount\r\n=1+1,-5\r\n-5,-5.20\r\n\tx,=1\r\n",
            $this->write(new CsvWriter(protectFormulas: false), $columns, $rows),
        );
    }

    public function test_header_is_protected_and_names_are_unique(): void
    {
        $this->assertSame("\"'=a\",b,b_2\r\n", $this->write(new CsvWriter, ['=a', 'b', 'b'], []));
    }

    public function test_binary_is_whole(): void
    {
        $bytes = random_bytes(5000);

        $this->assertStringContainsString('0x'.strtoupper(bin2hex($bytes))."\r\n", $this->write(new CsvWriter, ['b'], [[new RawBytes($bytes)]]));
    }

    public function test_encodings(): void
    {
        $this->assertSame("\xEF\xBB\xBFé\r\n", $this->write(new CsvWriter(encoding: ExportEncoding::Utf8Bom), ['é'], []));
        $this->assertSame("\xFF\xFE".mb_convert_encoding("é\r\n日\r\n", 'UTF-16LE', 'UTF-8'), $this->write(new CsvWriter(encoding: ExportEncoding::Utf16Le), ['é'], [['日']]));

        $writer = new CsvWriter(encoding: ExportEncoding::Windows1252);
        $this->assertSame("\xE9\r\n?\r\n\"a?\"\"\"\r\n", $this->write($writer, ['é'], [['日'], ['a?"']]));
        $this->assertSame(['1 character could not be written in Windows-1252 and was replaced by “?”.'], $writer->warnings());
    }
}
