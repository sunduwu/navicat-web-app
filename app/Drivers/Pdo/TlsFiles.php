<?php

declare(strict_types=1);

namespace App\Drivers\Pdo;

use App\Data\Database\Connection\SslConfig;
use Closure;
use RuntimeException;

/**
 * Uploaded TLS files as real files, for the drivers that only take paths (libpq,
 * mysqlnd), and only while a connection opens. Files get random names in a private
 * folder outside the web root and are deleted in `finally`; exports:prune removes any
 * left behind by a crashed process.
 */
final class TlsFiles
{
    private static ?string $directory = null;

    /**
     * Tests only: write somewhere else.
     */
    public static function useDirectory(?string $directory): void
    {
        self::$directory = $directory;
    }

    public static function directory(): string
    {
        return self::$directory ?? storage_path('app'.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'tls');
    }

    /**
     * @template T
     *
     * @param  Closure(array{ca: string|null, cert: string|null, key: string|null}): T  $connect
     * @return T
     */
    public static function with(?SslConfig $ssl, Closure $connect): mixed
    {
        $paths = ['ca' => null, 'cert' => null, 'key' => null];

        try {
            if ($ssl !== null) {
                foreach (['ca' => $ssl->ca(), 'cert' => $ssl->cert(), 'key' => $ssl->key()] as $name => $content) {
                    if ($content !== null) {
                        $paths[$name] = self::write($content);
                    }
                }
            }

            return $connect($paths);
        } finally {
            foreach ($paths as $path) {
                if ($path !== null && is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }

    /**
     * Delete files older than the given age (left by a process that died while connecting).
     */
    public static function prune(int $olderThanSeconds = 60): int
    {
        $removed = 0;

        foreach (glob(self::directory().DIRECTORY_SEPARATOR.'*.pem') ?: [] as $file) {
            $modified = @filemtime($file);

            if ($modified !== false && $modified < time() - $olderThanSeconds && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    private static function write(string $content): string
    {
        $directory = self::directory();

        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('The folder for TLS files cannot be created.');
        }

        $path = $directory.DIRECTORY_SEPARATOR.bin2hex(random_bytes(16)).'.pem';
        $handle = @fopen($path, 'xb');

        if ($handle === false) {
            throw new RuntimeException('A TLS file cannot be written.');
        }

        try {
            // Readable by this account only (ignored on Windows, where the folder's ACL applies).
            @chmod($path, 0600);

            if (fwrite($handle, $content) !== strlen($content)) {
                throw new RuntimeException('A TLS file cannot be written.');
            }
        } finally {
            fclose($handle);
        }

        return $path;
    }
}
