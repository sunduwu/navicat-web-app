<?php

declare(strict_types=1);

namespace App\Services\Export\Writers;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\RawBytes;
use App\Drivers\Pdo\PdoValueConverter;

/**
 * An array of objects, or one object per line. Numbers the server sent as text
 * (decimals, very large integers) stay text: JSON readers would round them.
 */
final class JsonWriter extends TextRowWriter
{
    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** @var list<string> Encoded, with the colon. */
    private array $keys = [];

    private bool $first = true;

    public function __construct(private readonly bool $lines = false)
    {
        parent::__construct();
    }

    public function startTable(string $name, array $columns): void
    {
        $names = ValueText::uniqueNames(array_map(static fn (ExportColumn $column): string => $column->name, $columns));
        $this->keys = array_map(static fn (string $name): string => json_encode($name, self::FLAGS).':', $names);

        if (! $this->lines) {
            $this->output->write('[');
        }
    }

    public function row(array $cells): void
    {
        $members = [];

        foreach ($cells as $index => $cell) {
            $members[] = $this->keys[$index].json_encode(match (true) {
                $cell instanceof RawBytes => ValueText::hex($cell),
                is_float($cell) && ! is_finite($cell) => ValueText::of($cell),
                // Readers parse JSON numbers as doubles: keep large integers exact as text.
                is_int($cell) => PdoValueConverter::safeInteger($cell),
                default => $cell,
            }, self::FLAGS);
        }

        $object = '{'.implode(',', $members).'}';
        $this->output->write($this->lines ? $object."\n" : ($this->first ? "\n" : ",\n").$object);
        $this->first = false;
    }

    public function endTable(): void
    {
        if (! $this->lines) {
            $this->output->write($this->first ? "]\n" : "\n]\n");
        }
    }
}
