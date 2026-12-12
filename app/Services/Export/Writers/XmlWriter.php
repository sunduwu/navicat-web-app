<?php

declare(strict_types=1);

namespace App\Services\Export\Writers;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\RawBytes;

/**
 * <rows><row><field name="…">…. Text that XML 1.0 cannot hold is written as base64.
 */
final class XmlWriter extends TextRowWriter
{
    private const INVALID = '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u';

    /** @var list<string> Escaped for an attribute. */
    private array $names = [];

    public function startTable(string $name, array $columns): void
    {
        $this->names = array_map(
            static fn (string $name): string => self::attribute($name),
            ValueText::uniqueNames(array_map(static fn (ExportColumn $column): string => $column->name, $columns)),
        );
        $this->output->write("<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rows xmlns:xsi=\"http://www.w3.org/2001/XMLSchema-instance\" name=\"".self::attribute($name)."\">\n");
    }

    public function row(array $cells): void
    {
        $xml = '  <row>';

        foreach ($cells as $index => $cell) {
            $xml .= '<field name="'.$this->names[$index].'"'.self::content($cell);
        }

        $this->output->write($xml."</row>\n");
    }

    public function endTable(): void
    {
        $this->output->write("</rows>\n");
    }

    private static function content(bool|int|float|string|RawBytes|null $cell): string
    {
        if ($cell === null) {
            return ' xsi:nil="true"/>';
        }

        $text = $cell instanceof RawBytes ? $cell->bytes : ValueText::of($cell);

        if ($cell instanceof RawBytes || preg_match(self::INVALID, $text) === 1) {
            return ' encoding="base64">'.base64_encode($text).'</field>';
        }

        // A parser turns a literal CR into a line feed.
        return '>'.str_replace("\r", '&#13;', htmlspecialchars($text, ENT_XML1 | ENT_NOQUOTES, 'UTF-8')).'</field>';
    }

    private static function attribute(string $text): string
    {
        $text = (string) preg_replace(self::INVALID, "\u{FFFD}", $text);

        return strtr(htmlspecialchars($text, ENT_XML1 | ENT_COMPAT, 'UTF-8'), ["\t" => '&#9;', "\n" => '&#10;', "\r" => '&#13;']);
    }
}
