<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Exceptions\Backup\BackupFailedException;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;

/**
 * Locks that keep two backups or restores of one database from running at once, even
 * on several workers (the cache store must be shared by them).
 */
final readonly class BackupLocks
{
    public function __construct(private Repository $cache) {}

    /** The lock of one database's backups. */
    public static function backupKey(?int $connectionId, string $database): string
    {
        return 'run:'.$connectionId.':'.sha1($database);
    }

    /** The lock of restores into one database. */
    public static function restoreKey(?int $connectionId, string $database): string
    {
        return 'restore:'.$connectionId.':'.sha1($database);
    }

    /**
     * Frees a lock whose holder is gone (a worker that died): its row was failed.
     */
    public function forceRelease(string $key): void
    {
        $this->lock($key, 1)->forceRelease();
    }

    public function lock(string $key, int $seconds): Lock
    {
        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            throw new BackupFailedException('internal', 'The cache store cannot hold locks.');
        }

        return $store->lock('backups:'.$key, $seconds);
    }
}
