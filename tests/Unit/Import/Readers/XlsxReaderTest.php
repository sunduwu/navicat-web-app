<?php

declare(strict_types=1);

namespace Tests\Unit\Import\Readers;

use App\Services\Import\Readers\XlsxReader;
use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use ZipArchive;

class XlsxReaderTest extends ReaderTestCase
{
    /**
     * @param  array<string, list<list<mixed>>>  $sheets
     */
    private function workbook(array $sheets): string
    {
        $path = $this->file('');
        $writer = new Writer;
        $writer->openToFile($path);
        $first = true;

        foreach ($sheets as $name => $rows) {
            $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName($name);
            $first = false;

            foreach ($rows as $row) {
                $writer->addRow(new Row(array_map(static fn (mixed $value): Cell => $value instanceof DateTimeImmutable
                    ? Cell::fromValue($value, (new Style)->setFormat($value->format('His') === '000000' ? 'yyyy-mm-dd' : 'yyyy-mm-dd hh:mm:ss'))
                    : (is_string($value) ? new Cell\StringCell($value, null) : Cell::fromValue($value)), $row)));
            }
        }

        $writer->close();

        return (string) file_get_contents($path);
    }

    private function reader(?string $sheet = null, bool $header = true): XlsxReader
    {
        return new XlsxReader(sys_get_temp_dir(), $sheet, $header);
    }

    private function replace(string $workbook, string $entry, string $from, string $to): string
    {
        $path = $this->file($workbook);
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = (string) $zip->getFromName($entry);
        $this->assertStringContainsString($from, $xml);
        $zip->addFromString($entry, str_replace($from, $to, $xml));
        $zip->close();

        return (string) file_get_contents($path);
    }

    public function test_cells(): void
    {
        $book = $this->workbook(['a' => [
            ['t', 'i', 'd', 'b', 'day', 'time', 'none', 'small'],
            ['=x é', 42, 1.5, true, new DateTimeImmutable('2024-02-29'), new DateTimeImmutable('2024-02-29 13:05:00'), null, 0.00001],
        ]]);

        $this->assertSame([['=x é', '42', '1.5', true, '2024-02-29', '2024-02-29 13:05:00', null, '0.00001']], $this->values($this->reader(), $book));
    }

    public function test_positions_and_short_rows(): void
    {
        $records = $this->records($this->reader(), $this->workbook(['a' => [['x', 'y'], [1, 2], [null], [3], [4, 5, 6]]]));

        $this->assertSame([2, 4, 5], array_map(static fn ($record) => $record->position, $records));
        $this->assertSame(['x' => '3', 'y' => null], $records[1]->values);
        $this->assertSame('The row has 3 cells, but the sheet has 2 columns.', $records[2]->error);
    }

    public function test_formulas_give_their_stored_value(): void
    {
        $book = $this->replace($this->workbook(['a' => [['x', 'y'], [7, 8]]]), 'xl/worksheets/sheet1.xml', '<v>7</v>', '<f>1+6</f><v>7</v>');
        $this->assertSame([['7', '8']], $this->values($this->reader(), $book));

        $book = $this->replace($this->workbook(['a' => [['x', 'y'], [7, 8]]]), 'xl/worksheets/sheet1.xml', '<v>7</v>', '<f>1+6</f>');
        $this->assertStringContainsString('“x”', (string) $this->records($this->reader(), $book)[0]->error);
    }

    public function test_an_error_cell_is_a_bad_row(): void
    {
        $xml = $this->workbook(['a' => [['x', 'y'], [7, 8]]]);
        $path = $this->file($xml);
        $zip = new ZipArchive;
        $zip->open($path);
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->addFromString('xl/worksheets/sheet1.xml', (string) preg_replace('/<c r="A2"[^>]*><v>7<\/v>/', '<c r="A2" t="e"><v>#REF!</v>', $sheet, -1, $count));
        $zip->close();
        $this->assertSame(1, $count);

        $this->assertStringContainsString('#REF!', (string) $this->records($this->reader(), (string) file_get_contents($path))[0]->error);
    }

    public function test_sheets(): void
    {
        $book = $this->workbook(['One' => [['x'], [1]], 'Two' => [['y'], [2]]]);
        $reader = $this->reader('Two');
        $reader->open($this->file($book));
        $this->assertSame(['One', 'Two'], $reader->sheets());
        $this->assertSame(['y'], $reader->fields());
        $reader->close();

        $this->assertSame([['1']], $this->values($this->reader(), $book));
        $this->assertSame([['x'], ['1']], $this->values($this->reader('One', false), $book));
        $this->assertSame('invalid_file', $this->failure($this->reader('Three'), $book)->errorCode);
        $this->assertSame('empty_file', $this->failure($this->reader(), $this->workbook(['One' => []]))->errorCode);
    }

    public function test_other_files_are_refused(): void
    {
        $this->assertSame('invalid_file', $this->failure($this->reader(), "id,name\n1,a\n")->errorCode);

        $path = $this->file('');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('a.txt', 'x');
        $zip->close();
        $this->assertSame('invalid_file', $this->failure($this->reader(), (string) file_get_contents($path))->errorCode);
    }

    public function test_a_file_that_unpacks_to_too_much_is_refused(): void
    {
        $book = $this->workbook(['a' => [['x'], [1]]]);
        // The unpacked size in the first central directory record.
        $at = (int) strpos($book, "PK\x01\x02");
        $book = substr_replace($book, pack('V', 2147483649), $at + 24, 4);

        $this->assertSame('file_too_large', $this->failure($this->reader(), $book)->errorCode);
    }
}
