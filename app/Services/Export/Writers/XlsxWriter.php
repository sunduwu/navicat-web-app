<?php

declare(strict_types=1);

namespace App\Services\Export\Writers;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\RawBytes;
use App\Exceptions\Export\ExportFailedException;
use App\Services\Export\SheetNames;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\BooleanCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Exception\OpenSpoutException;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

/**
 * An Excel workbook, written row by row through temporary files. Needs ext-zip.
 *
 * Text is always a text cell, so "=…" is never a formula. Numbers of more than 15
 * digits are text too: Excel would round them.
 *
 * The caller owns $tempDirectory and deletes it, also after abort().
 */
final class XlsxWriter implements RowWriter
{
    private const MAX_COLUMNS = 16384;

    private const MAX_CHARACTERS = 32767;

    private const EXACT_DIGITS = 15;

    private ?Writer $writer = null;

    private string $path = '';

    private string $table = '';

    /** @var list<ExportColumn> */
    private array $columns = [];

    private int $sheet = 0;

    private int $sheetRows = 0;

    private int $rows = 0;

    private int $bytes = 0;

    private int $replaced = 0;

    /** Values with a carriage return, which readers of the file turn into a line feed. */
    private int $carriageReturns = 0;

    public function __construct(
        private readonly bool $header,
        private readonly string $tempDirectory,
        private readonly int $maxRowsPerSheet = 1048575,
    ) {}

    public function open(string $path): void
    {
        $options = new Options;
        $options->setTempFolder($this->tempDirectory);
        $options->SHOULD_CREATE_NEW_SHEETS_AUTOMATICALLY = false;
        // Inline strings lose spaces at the ends of a value.
        $options->SHOULD_USE_INLINE_STRINGS = false;
        $this->path = $path;
        $this->writer = new Writer($options);
        $this->guard(static fn (Writer $writer) => $writer->openToFile($path));
    }

    public function startTable(string $name, array $columns): void
    {
        if (count($columns) > self::MAX_COLUMNS) {
            throw new ExportFailedException('too_many_columns', 'Excel allows at most 16,384 columns. Export to CSV instead.');
        }

        $this->table = $name;
        $this->columns = $columns;
        $this->startSheet();
    }

    public function row(array $cells): void
    {
        if ($this->sheetRows >= $this->maxRowsPerSheet) {
            $this->startSheet();
        }

        $this->rows++;
        $this->sheetRows++;
        $this->add(array_map($this->cell(...), $cells, $this->columns));
    }

    public function endTable(): void {}

    public function close(): void
    {
        $this->guard(static fn (Writer $writer) => $writer->close());
        $this->writer = null;
        clearstatcache(true, $this->path);
        $size = @filesize($this->path);

        if ($size === false || $size === 0) {
            throw self::diskError();
        }

        $this->bytes = $size;
    }

    public function abort(): void
    {
        // Its temporary files are closed with it; the caller deletes them.
        $this->writer = null;
    }

    public function bytesWritten(): int
    {
        return $this->bytes;
    }

    public function warnings(): array
    {
        $warnings = [];

        if ($this->replaced > 0) {
            $warnings[] = sprintf(
                '%s could not be written in Excel and %s replaced by “�”.',
                $this->replaced === 1 ? '1 character' : number_format($this->replaced).' characters',
                $this->replaced === 1 ? 'was' : 'were',
            );
        }

        if ($this->carriageReturns > 0) {
            $warnings[] = sprintf(
                '%s a carriage return, which Excel and other readers turn into a line break. Export to CSV to keep them.',
                $this->carriageReturns === 1 ? '1 value holds' : number_format($this->carriageReturns).' values hold',
            );
        }

        return $warnings;
    }

    private function startSheet(): void
    {
        $this->sheet++;
        $this->sheetRows = 0;
        $this->guard(function (Writer $writer): void {
            $sheet = $this->sheet === 1 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName(SheetNames::numbered($this->table, $this->sheet));
        });

        if ($this->header) {
            $names = ValueText::uniqueNames(array_map(static fn (ExportColumn $column): string => $column->name, $this->columns));
            $this->add(array_map(fn (string $name): Cell => $this->text($name, $name), $names));
        }
    }

    /**
     * @param  list<Cell>  $cells
     */
    private function add(array $cells): void
    {
        // OpenSpout casts floats to strings: -1 writes every digit, the default 14 does not.
        $precision = ini_set('precision', '-1');

        try {
            $this->guard(static fn (Writer $writer) => $writer->addRow(new Row($cells)));
        } finally {
            ini_set('precision', $precision === false ? '14' : $precision);
        }
    }

    private function cell(bool|int|float|string|RawBytes|null $value, ExportColumn $column): Cell
    {
        $this->bytes += is_string($value) ? strlen($value) : 8;

        return match (true) {
            $value === null => new EmptyCell(null, null),
            is_bool($value) => new BooleanCell($value, null),
            $value instanceof RawBytes => $this->text(ValueText::hex($value), $column->name),
            is_float($value) && is_finite($value) => new NumericCell($value, null),
            is_int($value) && abs($value) < 10 ** self::EXACT_DIGITS => new NumericCell($value, null),
            is_string($value) && $column->numeric && self::isExactNumber($value) => new NumericCell(str_contains($value, '.') ? (float) $value : (int) $value, null),
            default => $this->text(ValueText::of($value), $column->name),
        };
    }

    private function text(string $text, string $column): Cell
    {
        // Excel counts UTF-16 units.
        if (strlen($text) > self::MAX_CHARACTERS && strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')) / 2 > self::MAX_CHARACTERS) {
            throw new ExportFailedException('value_too_long', sprintf(
                'Row %d, "%s": the value is longer than Excel allows (32,767 characters). Export to CSV instead.',
                $this->rows,
                mb_strimwidth($column, 0, 80, '…', 'UTF-8'),
            ));
        }

        $text = (string) preg_replace('/[\x{FFFE}\x{FFFF}]/u', "\u{FFFD}", $text, count: $count);
        $this->replaced += $count;
        $this->carriageReturns += str_contains($text, "\r") ? 1 : 0;

        return new StringCell($text, null);
    }

    /**
     * A plain number whose digits a double holds exactly.
     */
    private static function isExactNumber(string $value): bool
    {
        return preg_match('/^-?(\d+)(?:\.(\d+))?$/', $value, $match) === 1
            && strlen(ltrim($match[1], '0').($match[2] ?? '')) <= self::EXACT_DIGITS;
    }

    /**
     * @param  callable(Writer): mixed  $use
     *
     * @throws ExportFailedException
     */
    private function guard(callable $use): void
    {
        if ($this->writer === null) {
            throw self::diskError();
        }

        try {
            $use($this->writer);
        } catch (OpenSpoutException) {
            throw self::diskError();
        }
    }

    private static function diskError(): ExportFailedException
    {
        return new ExportFailedException('disk_write_failed', 'The Excel file could not be written. The server may be out of disk space.');
    }
}
