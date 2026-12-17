<?php

declare(strict_types=1);

namespace App\Services\Import\Readers;

use App\Enums\ExportEncoding;
use App\Exceptions\Import\ImportFailedException;

/**
 * A text file as UTF-8, block by block. Bytes that cannot be decoded become the byte FF,
 * which UTF-8 never holds, so that the record they are in is found to be invalid. A
 * UTF-8 file is passed on as it is; its blocks can end inside a character.
 */
final class TextInput
{
    private const UNDEFINED_1252 = ["\x81", "\x8D", "\x8F", "\x90", "\x9D"];

    /** @var resource|null */
    private $file;

    private int $bytes = 0;

    private string $rest = '';

    /** @var array<string, string>|null */
    private ?array $table = null;

    /**
     * @param  int<1, max>  $blockBytes
     *
     * @throws ImportFailedException
     */
    public function __construct(string $path, private readonly ExportEncoding $encoding, private readonly int $blockBytes = 262144)
    {
        $file = @fopen($path, 'rb');

        if ($file === false) {
            throw new ImportFailedException('file_unreadable', 'The uploaded file could not be read.');
        }

        $this->file = $file;
        $start = (string) fread($file, 3);

        if ($encoding->mbName() === null && (str_starts_with($start, "\xFF\xFE") || str_starts_with($start, "\xFE\xFF"))) {
            $this->close();

            throw new ImportFailedException('invalid_file', 'This is a UTF-16 file, not UTF-8. Choose the encoding UTF-16LE.');
        }

        $mark = match (true) {
            $encoding->mbName() === null && str_starts_with($start, "\xEF\xBB\xBF") => 3,
            $encoding === ExportEncoding::Utf16Le && str_starts_with($start, "\xFF\xFE") => 2,
            default => 0,
        };
        fseek($file, $mark);
        $this->bytes = $mark;
    }

    /**
     * @return string|null The next block, or null at the end. A block can be empty.
     */
    public function read(): ?string
    {
        if ($this->file === null) {
            return null;
        }

        $block = (string) fread($this->file, $this->blockBytes);
        $this->bytes += strlen($block);

        if ($block === '') {
            $left = $this->rest;
            $this->rest = '';

            return $left === '' ? null : "\xFF";
        }

        return match ($this->encoding) {
            ExportEncoding::Utf8, ExportEncoding::Utf8Bom => $block,
            ExportEncoding::Windows1252 => strtr($block, $this->table ??= self::windows1252()),
            ExportEncoding::Utf16Le => $this->utf16($block),
        };
    }

    public function bytesRead(): int
    {
        return $this->bytes;
    }

    public function close(): void
    {
        if ($this->file !== null) {
            fclose($this->file);
            $this->file = null;
        }
    }

    private function utf16(string $block): string
    {
        $block = $this->rest.$block;
        $length = strlen($block);
        $keep = $length % 2;

        // A high surrogate waits for its other half.
        if ($length - $keep >= 2 && (ord($block[$length - $keep - 1]) & 0xFC) === 0xD8) {
            $keep += 2;
        }

        $this->rest = $keep === 0 ? '' : substr($block, -$keep);
        $block = substr($block, 0, $length - $keep);

        if (mb_check_encoding($block, 'UTF-16LE')) {
            return mb_convert_encoding($block, 'UTF-8', 'UTF-16LE');
        }

        $text = '';

        for ($i = 0; $i < strlen($block); $i += 2) {
            $unit = substr($block, $i, 2);

            if ((ord($unit[1]) & 0xFC) === 0xD8) {
                $unit .= substr($block, $i + 2, 2);
            }

            if (mb_check_encoding($unit, 'UTF-16LE')) {
                $text .= mb_convert_encoding($unit, 'UTF-8', 'UTF-16LE');
                $i += strlen($unit) - 2;
            } else {
                $text .= "\xFF";
            }
        }

        return $text;
    }

    /**
     * @return array<string, string>
     */
    private static function windows1252(): array
    {
        $table = [];

        for ($byte = 0x80; $byte <= 0xFF; $byte++) {
            $table[chr($byte)] = mb_convert_encoding(chr($byte), 'UTF-8', 'Windows-1252');
        }

        foreach (self::UNDEFINED_1252 as $byte) {
            $table[$byte] = "\xFF";
        }

        return $table;
    }
}
