<?php

declare(strict_types=1);

namespace App\Services\Import\Readers;

use App\Enums\ExportEncoding;

/**
 * Tab-separated text as the exports write it: one line per row, with \t \n \r \\ in
 * values and \N for NULL.
 */
final class TxtReader extends DelimitedReader
{
    private const ESCAPES = ['\\\\' => '\\', '\t' => "\t", '\n' => "\n", '\r' => "\r"];

    /**
     * @param  int<1, max>  $blockBytes
     */
    public function __construct(bool $header = true, ExportEncoding $encoding = ExportEncoding::Utf8, int $blockBytes = 262144)
    {
        parent::__construct($header, $encoding, $blockBytes);
    }

    protected function next(TextBuffer $buffer): ?array
    {
        while (true) {
            $end = strpos($buffer->text, "\n", $buffer->position);

            if ($end === false && ! $buffer->ended) {
                $buffer->more();

                continue;
            }

            if ($end === false && $buffer->position >= strlen($buffer->text)) {
                return null;
            }

            $line = $buffer->line;
            $raw = $buffer->take($end === false ? strlen($buffer->text) : $end + 1);
            $raw = (string) preg_replace('/\r?\n$/D', '', $raw);

            // The one value of a one-column row can be ''.
            if ($raw === '' && $this->columnCount() !== 1) {
                continue;
            }

            $error = null;
            $fields = [];

            foreach (explode("\t", $raw) as $field) {
                $fields[] = $field === '\N' ? null : $this->decode($field, $error);
            }

            return ['line' => $line, 'fields' => $fields, 'raw' => $raw, 'error' => $error];
        }
    }

    private function decode(string $field, ?string &$error): string
    {
        if (! str_contains($field, '\\')) {
            return $field;
        }

        for ($at = strpos($field, '\\'); $at !== false; $at = strpos($field, '\\', min($at + 2, strlen($field)))) {
            if (strpbrk($field[$at + 1] ?? ' ', '\\tnr') === false) {
                $error ??= sprintf('“%s” is not an escape of this format; a backslash is written “\\\\”.', mb_scrub(substr($field, $at, 2), 'UTF-8'));
            }
        }

        return strtr($field, self::ESCAPES);
    }
}
