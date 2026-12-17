<?php

declare(strict_types=1);

namespace App\Services\Import\Readers;

use App\Data\Import\ImportRecord;
use App\Enums\ExportEncoding;
use App\Exceptions\Import\ImportFailedException;

/**
 * An array of objects, or one object per line. In the second form a broken line is a bad
 * row; in the first, nothing after the break can be trusted.
 */
final class JsonReader implements RecordReader
{
    private const EXPECTED = 'The file must hold an array of objects, or one object per line.';

    private ?TextBuffer $buffer = null;

    private bool $array = false;

    /**
     * @param  int<1, max>  $blockBytes
     */
    public function __construct(private readonly int $blockBytes = 262144) {}

    public function open(string $path): void
    {
        $this->close();
        $this->buffer = new TextBuffer(new TextInput($path, ExportEncoding::Utf8, $this->blockBytes));
        $first = $this->buffer->nextCharacter();

        if ($first === '') {
            throw new ImportFailedException('empty_file', 'The file is empty.');
        }

        if ($first !== '[' && $first !== '{') {
            throw new ImportFailedException('invalid_file', self::EXPECTED);
        }

        $this->array = $first === '[';
    }

    public function fields(): array
    {
        return [];
    }

    public function records(): iterable
    {
        return $this->buffer === null ? [] : ($this->array ? $this->elements($this->buffer) : $this->lines($this->buffer));
    }

    public function bytesRead(): int
    {
        return $this->buffer?->bytesRead() ?? 0;
    }

    public function close(): void
    {
        $this->buffer?->close();
    }

    /**
     * @return iterable<ImportRecord>
     *
     * @throws ImportFailedException
     */
    private function elements(TextBuffer $buffer): iterable
    {
        $buffer->take($buffer->position + 1);
        $next = $buffer->nextCharacter();

        while ($next !== ']') {
            if ($next !== '{') {
                throw $this->broken($buffer->line, $next === '' ? 'The file ends too early.' : self::EXPECTED);
            }

            $line = $buffer->line;

            while (($end = JsonObjectScanner::end($buffer->text, $buffer->position)) === null) {
                if ($buffer->ended) {
                    throw $this->broken($line, 'The file ends inside an object.');
                }

                $buffer->more();
            }

            yield $this->record($line, $buffer->take($end)) ?? throw $this->broken($line, 'The object is not valid JSON.');
            $next = $buffer->nextCharacter();

            if ($next === ',') {
                $buffer->take($buffer->position + 1);
                $next = $buffer->nextCharacter();

                if ($next === ']') {
                    throw $this->broken($buffer->line, 'There is a comma after the last object.');
                }
            } elseif ($next !== ']') {
                throw $this->broken($buffer->line, $next === '' ? 'The file ends too early.' : 'There must be a comma between two objects.');
            }
        }

        $buffer->take($buffer->position + 1);

        if ($buffer->nextCharacter() !== '') {
            throw $this->broken($buffer->line, 'There is text after the end of the array.');
        }
    }

    /**
     * @return iterable<ImportRecord>
     *
     * @throws ImportFailedException
     */
    private function lines(TextBuffer $buffer): iterable
    {
        $first = true;

        while ($buffer->nextCharacter() !== '') {
            while (($end = strpos($buffer->text, "\n", $buffer->position)) === false && ! $buffer->ended) {
                $buffer->more();
            }

            $line = $buffer->line;
            $text = rtrim($buffer->take($end === false ? strlen($buffer->text) : $end + 1), " \t\r\n");
            $record = str_starts_with($text, '{') ? $this->record($line, $text) : null;

            if ($record === null && $first) {
                throw $this->broken($line, self::EXPECTED);
            }

            $first = false;

            yield $record ?? new ImportRecord($line, [], 'The line is not a valid JSON object.');
        }
    }

    private function record(int $line, string $json): ?ImportRecord
    {
        if (preg_match('//u', $json) !== 1) {
            return new ImportRecord($line, [], 'The row is not valid UTF-8 text.');
        }

        $object = JsonObjectScanner::members($json);

        return $object === null ? null : new ImportRecord(
            $line,
            $object['values'],
            $object['repeated'] === null ? null : sprintf('The row has the field “%s” more than once.', $object['repeated']),
        );
    }

    private function broken(int $line, string $reason): ImportFailedException
    {
        return new ImportFailedException('invalid_file', sprintf('The file cannot be read at line %d: %s', $line, $reason));
    }
}
