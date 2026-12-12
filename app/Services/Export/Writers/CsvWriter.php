<?php

declare(strict_types=1);

namespace App\Services\Export\Writers;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\RawBytes;
use App\Enums\ExportEncoding;

/**
 * RFC 4180 CSV. Text equal to the NULL text is quoted, so the two can be told apart.
 */
final class CsvWriter extends TextRowWriter
{
    /** @var list<ExportColumn> */
    private array $columns = [];

    public function __construct(
        private readonly string $delimiter = ',',
        private readonly bool $header = true,
        private readonly string $nullText = '',
        private readonly bool $protectFormulas = true,
        ExportEncoding $encoding = ExportEncoding::Utf8,
    ) {
        parent::__construct($encoding);
    }

    public function startTable(string $name, array $columns): void
    {
        $this->columns = $columns;

        if ($this->header) {
            $names = ValueText::uniqueNames(array_map(static fn (ExportColumn $column): string => $column->name, $columns));
            $this->line(array_map(fn (string $name): string => $this->field($name, false), $names));
        }
    }

    public function row(array $cells): void
    {
        $fields = [];

        foreach ($cells as $index => $cell) {
            $fields[] = match (true) {
                $cell === null => $this->nullText,
                $cell instanceof RawBytes => ValueText::hex($cell),
                is_string($cell) => $this->field($cell, $this->columns[$index]->numeric && is_numeric($cell)),
                default => $this->field(ValueText::of($cell), true),
            };
        }

        $this->line($fields);
    }

    /**
     * @param  list<string>  $fields
     */
    private function line(array $fields): void
    {
        $line = implode($this->delimiter, $fields);
        // An empty line would be read as no row at all.
        $this->output->write(($line === '' ? '""' : $line)."\r\n");
    }

    private function field(string $text, bool $number): string
    {
        $guard = $this->protectFormulas && ! $number && $text !== '' && strpbrk($text[0], "=+-@\t\r") !== false;

        if ($guard) {
            $text = "'".$text;
        }

        return $guard || $text === $this->nullText || strpbrk($text, $this->delimiter."\"\r\n") !== false
            ? '"'.str_replace('"', '""', $text).'"'
            : $text;
    }
}
