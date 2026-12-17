<?php

declare(strict_types=1);

namespace App\Services\Import\Readers;

use App\Enums\ExportEncoding;
use App\Exceptions\Import\ImportFailedException;

/**
 * RFC 4180 with any one-character delimiter. Unlike fgetcsv(), it tells a quoted field
 * from a bare one: only a bare field can be NULL.
 */
final class CsvReader extends DelimitedReader
{
    private readonly string $stops;

    /**
     * @param  int<1, max>  $blockBytes
     */
    public function __construct(
        private readonly string $delimiter = ',',
        bool $header = true,
        ExportEncoding $encoding = ExportEncoding::Utf8,
        private readonly string $nullText = '',
        private readonly bool $undoFormulaProtection = false,
        int $blockBytes = 262144,
    ) {
        parent::__construct($header, $encoding, $blockBytes);
        $this->stops = $delimiter."\r\n";
    }

    protected function next(TextBuffer $buffer): ?array
    {
        while (true) {
            $row = $this->parse($buffer);

            if ($row === null) {
                $buffer->more(); // the row goes on in the next block: start it again

                continue;
            }

            $line = $buffer->line;
            $raw = $buffer->take($row['end']);

            if (! $row['blank']) {
                return ['line' => $line, 'fields' => $row['fields'], 'raw' => $raw, 'error' => $row['error']];
            }

            if ($buffer->ended && $buffer->position >= strlen($buffer->text)) {
                return null;
            }
        }
    }

    /**
     * @return array{fields: non-empty-list<string|null>, end: int, blank: bool, error: string|null}|null Null when the text ends before the row does.
     *
     * @throws ImportFailedException
     */
    private function parse(TextBuffer $buffer): ?array
    {
        $text = $buffer->text;
        $length = strlen($text);
        $partial = ! $buffer->ended;
        $at = $buffer->position;
        $fields = [];
        $error = null;

        while (true) {
            if ($at >= $length && $partial) {
                return null;
            }

            $quoted = ($text[$at] ?? '') === '"';

            if ($quoted) {
                $field = $this->quoted($buffer, $at);

                if ($field === null) {
                    return null;
                }

                [$value, $at] = $field;
                $extra = strcspn($text, $this->stops, $at);

                if ($extra > 0) {
                    $error = 'There is text after a closing quote.';
                    $at += $extra;
                }
            } else {
                $size = strcspn($text, $this->stops, $at);
                $value = substr($text, $at, $size);
                $at += $size;
            }

            if ($at >= $length && $partial) {
                return null;
            }

            $fields[] = ! $quoted && $value === $this->nullText ? null : $this->unprotect($value);
            $stop = $text[$at] ?? '';

            if ($stop === $this->delimiter) {
                $at++;

                continue;
            }

            if ($stop === "\r" && $at + 1 >= $length && $partial) {
                return null;
            }

            $at += match ($stop) {
                '' => 0,
                "\r" => ($text[$at + 1] ?? '') === "\n" ? 2 : 1,
                default => 1,
            };

            return ['fields' => $fields, 'end' => $at, 'blank' => count($fields) === 1 && ! $quoted && $value === '', 'error' => $error];
        }
    }

    /**
     * @return array{string, int}|null The value and where it ends; null when the text ends first.
     *
     * @throws ImportFailedException
     */
    private function quoted(TextBuffer $buffer, int $at): ?array
    {
        $text = $buffer->text;
        $value = '';
        $from = $at + 1;

        while (true) {
            $close = $from <= strlen($text) ? strpos($text, '"', $from) : false;

            if ($close === false && $buffer->ended) {
                throw new ImportFailedException('invalid_file', sprintf('A quote opened in the row on line %d is never closed.', $buffer->line));
            }

            if ($close === false || ($close + 1 >= strlen($text) && ! $buffer->ended)) {
                return null;
            }

            if (($text[$close + 1] ?? '') !== '"') {
                return [$value.substr($text, $from, $close - $from), $close + 1];
            }

            $value .= substr($text, $from, $close - $from + 1);
            $from = $close + 2;
        }
    }

    private function unprotect(string $value): string
    {
        return $this->undoFormulaProtection && strlen($value) > 1 && $value[0] === "'" && strpbrk($value[1], "=+-@\t\r") !== false
            ? substr($value, 1)
            : $value;
    }
}
