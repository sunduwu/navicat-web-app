<?php

declare(strict_types=1);

namespace App\Services\Backup\Files;

use App\Exceptions\Backup\BackupFailedException;
use Generator;

/**
 * Reads a gzip file line by line (a line longer than the chunk size comes in pieces).
 */
final class GzipLines
{
    private const CHUNK = 1048576;

    /**
     * @param  (\Closure(int): void)|null  $onRead  Gets the uncompressed bytes read so far.
     * @return Generator<int, string>
     */
    public static function read(string $path, ?\Closure $onRead = null): Generator
    {
        $handle = @gzopen($path, 'rb');
        if ($handle === false) {
            throw new BackupFailedException('backup_missing', 'This backup file is damaged or missing.');
        }

        try {
            while (! gzeof($handle)) {
                $line = gzgets($handle, self::CHUNK);
                if ($line === false) {
                    if (! gzeof($handle)) {
                        throw new BackupFailedException('backup_damaged', 'This backup file is damaged or missing.');
                    }
                    break;
                }
                $position = gztell($handle);
                if ($onRead !== null && $position !== false) {
                    $onRead($position);
                }
                yield $line;
            }
        } finally {
            gzclose($handle);
        }
    }
}
