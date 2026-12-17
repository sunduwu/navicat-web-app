<?php

declare(strict_types=1);

namespace Tests\Unit\Export\Writers;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\RawBytes;
use App\Exceptions\Export\ExportFailedException;
use App\Services\Export\Writers\XlsxWriter;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use SimpleXMLElement;
use ZipArchive;

#[RequiresPhpExtension('zip')]
final class XlsxWriterTest extends WriterTestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/dbs_export_'.bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $this->deleteTree($this->directory);
        parent::tearDown();
    }

    private function deleteTree(string $directory): void
    {
        foreach (array_diff((array) scandir($directory), ['.', '..']) as $entry) {
            is_dir($directory.'/'.$entry) ? $this->deleteTree($directory.'/'.$entry) : unlink($directory.'/'.$entry);
        }

        rmdir($directory);
    }

    /**
     * @return array<string, list<list<mixed>>>
     */
    private function sheets(): array
    {
        $options = new Options;
        $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
        $reader = new Reader($options);
        $reader->open($this->path);
        $sheets = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            $sheets[$sheet->getName()] = [];

            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()][] = $row->toArray();
            }
        }

        $reader->close();

        return $sheets;
    }

    /**
     * Type and raw content of the first sheet's cells, read without OpenSpout.
     *
     * @return array<string, array{string, string}>
     */
    private function cells(): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->path));
        $strings = new SimpleXMLElement((string) $zip->getFromName('xl/sharedStrings.xml'));
        $sheet = new SimpleXMLElement((string) $zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->close();
        $cells = [];

        foreach ($sheet->sheetData->row as $row) {
            foreach ($row->c as $cell) {
                $this->assertCount(0, $cell->f, 'No formulas.');
                $type = (string) $cell['t'];
                $value = (string) $cell->v;
                $cells[(string) $cell['r']] = [$type, $type === 's' ? (string) $strings->si[(int) $value]->t : $value];
            }
        }

        return $cells;
    }

    public function test_values_keep_their_type_and_digits(): void
    {
        $number = static fn (string $name): ExportColumn => new ExportColumn($name, 'numeric', numeric: true);

        $this->write(
            new XlsxWriter(true, $this->directory),
            ['f', 'i', $number('big'), $number('dec'), $number('long'), 'float', 'space', 'b', 'bin', 'id', $number('text')],
            [['=1+1', 42, '1234567890123456', '10.50', '12345678901234.567', 123456789.12345679, " x\n ", true, new RawBytes("\xFF"), '007', '42']],
        );

        $this->assertSame([
            ['s', '=1+1'], ['', '42'], ['s', '1234567890123456'], ['', '10.5'], ['s', '12345678901234.567'],
            ['', '123456789.12345679'], ['s', " x\n "], ['b', '1'], ['s', '0xFF'], ['s', '007'], ['', '42'],
        ], array_slice(array_values($this->cells()), 11));
    }

    public function test_null_is_empty_and_blank_rows_stay(): void
    {
        $this->write(new XlsxWriter(true, $this->directory), ['a', 'b'], [[null, 'x'], [null, null], ['y', '']]);

        $this->assertSame(['s', 'x'], $this->cells()['B2']);
        $this->assertSame(['s', 'y'], $this->cells()['A4']);
        $this->assertArrayNotHasKey('A2', $this->cells());
    }

    public function test_more_rows_than_a_sheet_holds_continue_on_the_next(): void
    {
        $this->write(new XlsxWriter(true, $this->directory, 2), ['n'], [[1], [2], [3], [4], [5]]);

        $this->assertSame(['t' => [['n'], [1], [2]], 't (2)' => [['n'], [3], [4]], 't (3)' => [['n'], [5]]], $this->sheets());
    }

    public function test_value_over_excels_limit_fails_by_row_and_column(): void
    {
        $writer = new XlsxWriter(true, $this->directory);
        $writer->open($this->path);
        $writer->startTable('t', [new ExportColumn('id'), new ExportColumn('notes')]);
        $writer->row([1, str_repeat('é', 32767)]);

        try {
            $writer->row([2, str_repeat('x', 32768)]);
            $this->fail('Expected the value to be refused.');
        } catch (ExportFailedException $exception) {
            $this->assertSame('value_too_long', $exception->errorCode);
            $this->assertSame('Row 2, "notes": the value is longer than Excel allows (32,767 characters). Export to CSV instead.', $exception->getMessage());
        } finally {
            $writer->abort();
        }
    }

    public function test_too_many_columns_are_refused(): void
    {
        $writer = new XlsxWriter(true, $this->directory);
        $writer->open($this->path);

        try {
            $writer->startTable('t', array_map(static fn (int $i): ExportColumn => new ExportColumn('c'.$i), range(1, 16385)));
            $this->fail('Expected the table to be refused.');
        } catch (ExportFailedException $exception) {
            $this->assertSame('too_many_columns', $exception->errorCode);
        } finally {
            $writer->abort();
        }
    }

    public function test_characters_excel_cannot_hold_are_replaced_and_counted(): void
    {
        $writer = new XlsxWriter(false, $this->directory);
        $this->write($writer, ['a'], [["a\u{FFFE}b\u{FFFF}"]]);

        $this->assertSame(['s', "a\u{FFFD}b\u{FFFD}"], $this->cells()['A1']);
        $this->assertSame(['2 characters could not be written in Excel and were replaced by “�”.'], $writer->warnings());
    }

    public function test_carriage_returns_are_counted(): void
    {
        $writer = new XlsxWriter(false, $this->directory);
        $this->write($writer, ['a'], [["a\r\nb"], ["c\rd"], ['e']]);

        $this->assertSame(['2 values hold a carriage return, which Excel and other readers turn into a line break. Export to CSV to keep them.'], $writer->warnings());
    }
}
