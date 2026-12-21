<?php

declare(strict_types=1);

namespace App\Services\Backup\Files;

use App\Exceptions\Backup\BackupFailedException;
use DeflateContext;

/**
 * Writes a gzip file as data arrives and counts the compressed bytes on disk.
 */
final class GzipWriter
{
    /** @var resource */
    private $handle;

    private DeflateContext $deflate;

    private int $bytes = 0;

    public function __construct(string $path)
    {
        $handle = @fopen($path, 'wb');
        $deflate = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
        if ($handle === false || $deflate === false) {
            throw new BackupFailedException('disk_write_failed', 'The backup file could not be written.');
        }
        $this->handle = $handle;
        $this->deflate = $deflate;
    }

    /** Compressed bytes written so far. */
    public function write(string $data): int
    {
        $this->put((string) deflate_add($this->deflate, $data, ZLIB_NO_FLUSH));

        return $this->bytes;
    }

    public function close(): int
    {
        $this->put((string) deflate_add($this->deflate, '', ZLIB_FINISH));
        fclose($this->handle);

        return $this->bytes;
    }

    private function put(string $compressed): void
    {
        if ($compressed === '') {
            return;
        }
        if (fwrite($this->handle, $compressed) !== strlen($compressed)) {
            throw new BackupFailedException('disk_write_failed', 'The backup file could not be written.');
        }
        $this->bytes += strlen($compressed);
    }
}
