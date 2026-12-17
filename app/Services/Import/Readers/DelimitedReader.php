<?php

declare(strict_types=1);

namespace App\Services\Import\Readers;

use App\Data\Import\ImportLimits;
use App\Data\Import\ImportRecord;
use App\Enums\ExportEncoding;
use App\Exceptions\Import\ImportFailedException;
use App\Services\Export\Writers\ValueText;

/**
 * What CSV and TXT have in common: names from a header row or made up, and the same
 * number of fields in every row.
 */
abstract class DelimitedReader implements RecordReader
{
    private ?TextBuffer $buffer = null;

    /** @var list<string> */
    private array $names = [];

    /** @var array{line: int, fields: non-empty-list<string|null>, raw: string, error: string|null}|null The first row of a file without a header. */
    private ?array $first = null;

    /**
     * @param  int<1, max>  $blockBytes
     */
    public function __construct(
        private readonly bool $header,
        private readonly ExportEncoding $encoding,
        private readonly int $blockBytes,
    ) {}

    public function open(string $path): void
    {
        $this->close();
        $this->names = [];
        $this->buffer = new TextBuffer(new TextInput($path, $this->encoding, $this->blockBytes));
        $first = $this->next($this->buffer);

        if ($first === null) {
            throw new ImportFailedException('empty_file', 'The file is empty.');
        }

        if (count($first['fields']) > ImportLimits::MAX_COLUMNS) {
            throw new ImportFailedException('too_many_columns', sprintf('The file has more than %d columns.', ImportLimits::MAX_COLUMNS));
        }

        if (! $this->header) {
            $this->first = $first;
            $this->names = array_map(static fn (int $number): string => 'column'.$number, range(1, count($first['fields'])));

            return;
        }

        if ($first['error'] !== null || preg_match('//u', $first['raw']) !== 1) {
            throw new ImportFailedException('invalid_file', 'The header row cannot be read. '.($first['error'] ?? $this->notText()));
        }

        $this->names = ValueText::uniqueNames(array_map(
            static fn (?string $name, int $index): string => $name === null || $name === '' ? 'column'.($index + 1) : $name,
            $first['fields'],
            array_keys($first['fields']),
        ));
    }

    public function fields(): array
    {
        return $this->names;
    }

    public function records(): iterable
    {
        if ($this->buffer === null) {
            return;
        }

        $row = $this->first ?? $this->next($this->buffer);
        $this->first = null;

        while ($row !== null) {
            yield $this->record($row);
            $row = $this->next($this->buffer);
        }
    }

    public function bytesRead(): int
    {
        return $this->buffer?->bytesRead() ?? 0;
    }

    public function close(): void
    {
        $this->buffer?->close();
        $this->first = null;
    }

    /**
     * The next row that is not blank, or null at the end.
     *
     * @return array{line: int, fields: non-empty-list<string|null>, raw: string, error: string|null}|null
     *
     * @throws ImportFailedException
     */
    abstract protected function next(TextBuffer $buffer): ?array;

    protected function columnCount(): int
    {
        return count($this->names);
    }

    private function notText(): string
    {
        return sprintf('The row is not valid %s text.', $this->encoding->label());
    }

    /**
     * @param  array{line: int, fields: non-empty-list<string|null>, raw: string, error: string|null}  $row
     */
    private function record(array $row): ImportRecord
    {
        $found = count($row['fields']);
        $expected = count($this->names);
        $error = match (true) {
            preg_match('//u', $row['raw']) !== 1 => $this->notText(),
            $row['error'] !== null => $row['error'],
            $found !== $expected => sprintf('The row has %d field%s, but the file has %d column%s.', $found, $found === 1 ? '' : 's', $expected, $expected === 1 ? '' : 's'),
            default => null,
        };
        $both = min($found, $expected);

        return new ImportRecord(
            $row['line'],
            $found === $expected
                ? array_combine($this->names, $row['fields'])
                : array_combine(array_slice($this->names, 0, $both), array_slice($row['fields'], 0, $both)),
            $error,
        );
    }
}
