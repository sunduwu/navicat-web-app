<?php

declare(strict_types=1);

namespace App\Services\Export\Writers;

use App\Enums\ExportEncoding;
use App\Exceptions\Export\ExportFailedException;

/**
 * A buffered text file in one encoding. Text goes in as UTF-8.
 */
final class TextOutput
{
    private const BUFFER_BYTES = 65536;

    /** @var resource|null */
    private $handle = null;

    private string $buffer = '';

    private int $bytes = 0;

    private int $replaced = 0;

    public function __construct(private readonly ExportEncoding $encoding = ExportEncoding::Utf8) {}

    /**
     * @throws ExportFailedException
     */
    public function open(string $path): void
    {
        $handle = @fopen($path, 'wb');

        if ($handle === false) {
            throw self::diskError();
        }

        $this->handle = $handle;
        $this->buffer = $this->encoding->byteOrderMark();
    }

    /**
     * @throws ExportFailedException
     */
    public function write(string $text): void
    {
        $this->buffer .= $this->encode($text);

        if (strlen($this->buffer) >= self::BUFFER_BYTES) {
            $this->flush();
        }
    }

    /**
     * @throws ExportFailedException
     */
    public function close(): void
    {
        $this->flush();

        if ($this->handle !== null && ! fclose($this->handle)) {
            $this->handle = null;

            throw self::diskError();
        }

        $this->handle = null;
    }

    public function abort(): void
    {
        if ($this->handle !== null) {
            @fclose($this->handle);
        }

        $this->handle = null;
        $this->buffer = '';
    }

    public function bytesWritten(): int
    {
        return $this->bytes + strlen($this->buffer);
    }

    /**
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->replaced === 0 ? [] : [sprintf(
            '%s could not be written in %s and %s replaced by “?”.',
            $this->replaced === 1 ? '1 character' : number_format($this->replaced).' characters',
            $this->encoding->label(),
            $this->replaced === 1 ? 'was' : 'were',
        )];
    }

    private function encode(string $text): string
    {
        $name = $this->encoding->mbName();

        if ($name === null) {
            return $text;
        }

        $encoded = (string) mb_convert_encoding($text, $name, 'UTF-8');
        $back = (string) mb_convert_encoding($encoded, 'UTF-8', $name);

        if ($back !== $text) {
            $this->replaced += count(array_diff_assoc(mb_str_split($text), mb_str_split($back)));
        }

        return $encoded;
    }

    private function flush(): void
    {
        if ($this->buffer === '' || $this->handle === null) {
            return;
        }

        if (@fwrite($this->handle, $this->buffer) !== strlen($this->buffer)) {
            throw self::diskError();
        }

        $this->bytes += strlen($this->buffer);
        $this->buffer = '';
    }

    private static function diskError(): ExportFailedException
    {
        return new ExportFailedException('disk_write_failed', 'The export file could not be written. The server may be out of disk space.');
    }
}
