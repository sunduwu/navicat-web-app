<?php

declare(strict_types=1);

namespace App\Services\Export\Writers;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\RawBytes;
use App\Enums\ExportEncoding;

/**
 * Tab-separated text: one line per row, whatever the values hold. NULL is \N.
 */
final class TxtWriter extends TextRowWriter
{
    private const ESCAPES = ['\\' => '\\\\', "\t" => '\t', "\n" => '\n', "\r" => '\r'];

    public function __construct(private readonly bool $header = true, ExportEncoding $encoding = ExportEncoding::Utf8)
    {
        parent::__construct($encoding);
    }

    public function startTable(string $name, array $columns): void
    {
        if ($this->header) {
            $this->row(ValueText::uniqueNames(array_map(static fn (ExportColumn $column): string => $column->name, $columns)));
        }
    }

    public function row(array $cells): void
    {
        $this->output->write(implode("\t", array_map(static fn (bool|int|float|string|RawBytes|null $cell): string => match (true) {
            $cell === null => '\N',
            $cell instanceof RawBytes => ValueText::hex($cell),
            default => strtr(ValueText::of($cell), self::ESCAPES),
        }, $cells))."\n");
    }
}
