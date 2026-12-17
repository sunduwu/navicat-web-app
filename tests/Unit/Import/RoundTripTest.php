<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\RawBytes;
use App\Enums\ExportEncoding;
use App\Enums\ImportFormat;
use App\Services\Export\Writers\CsvWriter;
use App\Services\Export\Writers\JsonWriter;
use App\Services\Export\Writers\RowWriter;
use App\Services\Export\Writers\TxtWriter;
use App\Services\Export\Writers\XlsxWriter;
use App\Services\Export\Writers\XmlWriter;
use App\Services\Import\ReaderFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\Unit\Import\Readers\ReaderTestCase;

/**
 * What the exports write, the imports read back unchanged.
 */
class RoundTripTest extends ReaderTestCase
{
    /**
     * @return array<string, array{ImportFormat, \Closure(): RowWriter, array<string, mixed>}>
     */
    public static function formats(): array
    {
        return [
            'csv' => [ImportFormat::Csv, static fn (): RowWriter => new CsvWriter, ['undoFormulaProtection' => true]],
            'csv ; utf-16' => [ImportFormat::Csv, static fn (): RowWriter => new CsvWriter(delimiter: ';', nullText: '\N', encoding: ExportEncoding::Utf16Le), ['delimiter' => ';', 'nullText' => '\N', 'encoding' => 'utf-16le', 'undoFormulaProtection' => true]],
            'txt' => [ImportFormat::Txt, static fn (): RowWriter => new TxtWriter, []],
            'json' => [ImportFormat::Json, static fn (): RowWriter => new JsonWriter, []],
            'json lines' => [ImportFormat::Json, static fn (): RowWriter => new JsonWriter(lines: true), []],
            'xml' => [ImportFormat::Xml, static fn (): RowWriter => new XmlWriter, []],
            'xlsx' => [ImportFormat::Xlsx, static fn (): RowWriter => new XlsxWriter(true, sys_get_temp_dir()), []],
        ];
    }

    /**
     * @param  \Closure(): RowWriter  $writer
     * @param  array<string, mixed>  $options
     */
    #[DataProvider('formats')]
    public function test_round_trip(ImportFormat $format, \Closure $writer, array $options): void
    {
        $columns = [
            new ExportColumn('id', 'bigint', false, true), new ExportColumn('big', 'decimal', false, true),
            new ExportColumn('text', 'text', false, false), new ExportColumn('2024', 'text', false, false), new ExportColumn('bin', 'blob', true, false),
        ];
        $rows = [
            [1, '12345678901234567890', "quote \" ; , ' \t \\N \\ 日😀", '=1+1', new RawBytes("\x00\xFF")],
            [-5, '-0.10', "two\r\nlines\nmore\rcr", null, null],
            [9007199254740993, '1.50', '', '\N', new RawBytes('')],
        ];
        $path = $this->file('');
        $output = $writer();
        $output->open($path);
        $output->startTable('t', $columns);
        array_map($output->row(...), $rows);
        $output->endTable();
        $output->close();

        $reader = (new ReaderFactory(new CallbackExtensionInspector(static fn (): bool => true)))->make($format, $options, sys_get_temp_dir());
        $values = $this->values($reader, (string) file_get_contents($path));

        $hex = static fn (string $bytes): mixed => $format === ImportFormat::Xml ? ['bytes' => $bytes] : '0x'.strtoupper(bin2hex($bytes));
        // Excel files keep no carriage return; the export warns about it.
        $lines = $format === ImportFormat::Xlsx ? "two\nlines\nmore\ncr" : "two\r\nlines\nmore\rcr";
        $this->assertSame([
            ['1', '12345678901234567890', "quote \" ; , ' \t \\N \\ 日😀", '=1+1', $hex("\x00\xFF")],
            ['-5', $format === ImportFormat::Xlsx ? '-0.1' : '-0.10', $lines, null, null],
            ['9007199254740993', $format === ImportFormat::Xlsx ? '1.5' : '1.50', '', '\N', $hex('')],
        ], $values);
    }
}
