<?php

declare(strict_types=1);

namespace App\Services\Import\Readers;

use App\Data\Import\ImportLimits;
use App\Exceptions\Import\ImportFailedException;

/**
 * The part of a text file a reader looks at: from the start of the current record to the
 * end of the last block read.
 */
final class TextBuffer
{
    public string $text = '';

    public int $position = 0;

    /** The line `position` is on. */
    public int $line = 1;

    /** Whether `text` reaches the end of the file. */
    public bool $ended = false;

    public function __construct(private readonly TextInput $input) {}

    /**
     * Read one more block; what lies before `position` is dropped.
     *
     * @throws ImportFailedException
     */
    public function more(): void
    {
        $this->assertRowSize(strlen($this->text) - $this->position);
        $block = $this->input->read();

        if ($block === null) {
            $this->ended = true;

            return;
        }

        $this->text = substr($this->text, $this->position).$block;
        $this->position = 0;
    }

    /**
     * Give the text up to `$end` and go on after it.
     *
     * @throws ImportFailedException
     */
    public function take(int $end): string
    {
        $this->assertRowSize($end - $this->position);
        $text = substr($this->text, $this->position, $end - $this->position);
        $this->position = $end;
        $this->line += substr_count($text, "\n") ?: substr_count($text, "\r");

        return $text;
    }

    /**
     * Skip blanks and line breaks. Returns the next character, or '' at the end.
     *
     * @throws ImportFailedException
     */
    public function nextCharacter(): string
    {
        while (true) {
            $blanks = strspn($this->text, " \t\r\n", $this->position);
            $this->line += substr_count($this->text, "\n", $this->position, $blanks);
            $this->position += $blanks;

            if ($this->position < strlen($this->text) || $this->ended) {
                return $this->text[$this->position] ?? '';
            }

            $this->more();
        }
    }

    public function close(): void
    {
        $this->input->close();
        $this->text = '';
    }

    public function bytesRead(): int
    {
        return $this->input->bytesRead();
    }

    private function assertRowSize(int $bytes): void
    {
        if ($bytes > ImportLimits::MAX_ROW_BYTES) {
            throw new ImportFailedException('row_too_large', sprintf('The row that starts on line %d is larger than %d MB. A quote that is never closed can cause this.', $this->line, ImportLimits::MAX_ROW_BYTES / 1048576));
        }
    }
}
