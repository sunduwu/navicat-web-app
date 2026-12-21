<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Data\Backup\BackupLimits;
use App\Enums\Backup\BackupContent;
use App\Enums\Backup\BackupStatus;
use App\Enums\DatabaseType;
use App\Exceptions\Backup\BackupFailedException;
use App\Models\DatabaseBackup;
use Closure;
use Illuminate\Filesystem\Filesystem;

/**
 * Backup files on the server (Phase 9B): "<uuid>.<ext>" when complete, "….part" while
 * they are written. Names never hold a database name. A SHA-256 checksum is kept with
 * each finished backup and checked before it is restored or downloaded.
 */
final class BackupStorage
{
    public const DISK_FULL = 'The server does not have enough free disk space for this backup.';

    /** @var Closure(string): (int|float|false) */
    private readonly Closure $freeSpace;

    /**
     * @param  (Closure(string): (int|float|false))|null  $freeSpace  Free bytes of the folder (tests replace it).
     */
    public function __construct(
        private readonly BackupLimits $limits,
        private readonly Filesystem $files,
        private readonly string $root,
        ?Closure $freeSpace = null,
    ) {
        $this->freeSpace = $freeSpace ?? static fn (string $path): float|false => @disk_free_space($path);
    }

    /**
     * The file extension of a backup.
     */
    public static function extension(DatabaseType $engine, BackupContent $content, bool $wholeDatabase): string
    {
        return match ($engine) {
            DatabaseType::PostgreSQL => 'dump',
            DatabaseType::SQLite => $wholeDatabase && $content === BackupContent::Both ? 'sqlite.gz' : 'sql.gz',
            default => 'sql.gz',
        };
    }

    public function root(): string
    {
        return $this->root;
    }

    /**
     * Names the backup's file and returns the path to write to.
     *
     * @throws BackupFailedException
     */
    public function begin(DatabaseBackup $backup, string $extension): string
    {
        $backup->forceFill(['file_path' => $backup->id.'.'.$extension]);
        if ($backup->exists) {
            $backup->save();
        }
        $this->files->ensureDirectoryExists($this->root, 0700);
        $this->assertRoom();

        return $this->path($backup).'.part';
    }

    /**
     * Gives the finished file its name, size and checksum.
     *
     * @throws BackupFailedException
     */
    public function commit(DatabaseBackup $backup): void
    {
        $path = $this->path($backup);
        if (! @rename($path.'.part', $path)) {
            throw new BackupFailedException('disk_write_failed', 'The backup file could not be saved.');
        }

        $backup->forceFill(['bytes' => (int) filesize($path), 'checksum' => (string) hash_file('sha256', $path)]);
    }

    public function discard(DatabaseBackup $backup): void
    {
        if ($backup->file_path === null) {
            return;
        }

        $path = $this->path($backup);
        // .part.sqlite: SQLite's uncompressed copy, before it is gzipped into .part.
        $this->files->delete([$path.'.part', $path.'.part.sqlite', $path]);
    }

    /**
     * Removes partial files no pending backup is writing (a worker that died). Returns
     * how many went.
     */
    public function pruneOrphans(): int
    {
        $removed = 0;
        foreach (glob($this->root.DIRECTORY_SEPARATOR.'*.part*') ?: [] as $file) {
            $id = strstr(basename($file), '.', true);
            $pending = $id !== false && DatabaseBackup::query()->whereKey($id)
                ->whereIn('status', [BackupStatus::Queued->value, BackupStatus::Running->value])->exists();
            if (! $pending && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    public function path(DatabaseBackup $backup): string
    {
        return $this->root.DIRECTORY_SEPARATOR.basename((string) $backup->file_path);
    }

    public function exists(DatabaseBackup $backup): bool
    {
        return $backup->file_path !== null && is_file($this->path($backup));
    }

    /**
     * Whether the file is there and unchanged since the backup finished.
     */
    public function verify(DatabaseBackup $backup): bool
    {
        return $this->exists($backup)
            && $backup->checksum !== null
            && hash_equals($backup->checksum, (string) hash_file('sha256', $this->path($backup)));
    }

    /**
     * Refuses to go on when free space falls below the minimum, or when all backups
     * together with the one being written would pass the total limit.
     *
     * @throws BackupFailedException
     */
    public function assertRoom(int $bytesSoFar = 0): void
    {
        $free = ($this->freeSpace)(is_dir($this->root) ? $this->root : dirname($this->root));
        if ($free !== false && $free < $this->limits->minFreeBytes) {
            throw new BackupFailedException('disk_full', self::DISK_FULL);
        }

        if ($this->totalBytes() + $bytesSoFar > $this->limits->maxTotalBytes) {
            throw new BackupFailedException('disk_full', self::DISK_FULL);
        }
    }

    /**
     * Bytes of all finished backup files.
     */
    public function totalBytes(): int
    {
        if (! is_dir($this->root)) {
            return 0;
        }

        $total = 0;
        foreach (glob($this->root.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            if (! str_ends_with($file, '.part') && is_file($file)) {
                $total += (int) filesize($file);
            }
        }

        return $total;
    }
}
