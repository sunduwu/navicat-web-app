<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Data\Export\ExportLimits;
use App\Enums\ExportStatus;
use App\Exceptions\Export\ExportFailedException;
use App\Models\DataExport;
use FilesystemIterator;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The files of exports on their private disk: "<random>.<ext>" when complete,
 * "….part" and the directory "….tmp" while they are written.
 */
final readonly class ExportStorage
{
    /** Added to the time limit before a silent export counts as dead. */
    private const STALL_MARGIN_SECONDS = 120;

    public function __construct(private ExportLimits $limits, private Filesystem $files) {}

    /**
     * The path to write to. The export's row names the file first, so that a crash
     * leaves nothing unaccounted for.
     *
     * @throws ExportFailedException
     */
    public function begin(DataExport $export): string
    {
        $export->forceFill(['file_path' => Str::random(40).'.'.$export->extension()])->save();
        $this->files->ensureDirectoryExists($this->disk()->path(''));
        $this->assertRoom();

        return $this->path($export).'.part';
    }

    /**
     * A directory for an export's intermediate files.
     */
    public function tempDirectory(DataExport $export): string
    {
        $directory = $this->path($export).'.tmp';
        $this->files->ensureDirectoryExists($directory);

        return $directory;
    }

    /**
     * Give the finished file its final name: only complete files ever have one.
     *
     * @throws ExportFailedException
     */
    public function commit(DataExport $export): void
    {
        $path = $this->path($export);
        $this->files->deleteDirectory($path.'.tmp');

        if (! @rename($path.'.part', $path)) {
            throw new ExportFailedException('disk_write_failed', 'The export file could not be saved.');
        }
    }

    /**
     * Remove whatever there is of the export's file.
     */
    public function discard(DataExport $export): void
    {
        if ($export->file_path === null) {
            return;
        }

        $path = $this->path($export);
        $this->files->deleteDirectory($path.'.tmp');
        $this->files->delete([$path.'.part', $path]);
    }

    public function path(DataExport $export): string
    {
        return $this->disk()->path((string) $export->file_path);
    }

    public function exists(DataExport $export): bool
    {
        return $export->file_path !== null && is_file($this->path($export));
    }

    /**
     * @param  int  $bytes  About to be written.
     *
     * @throws ExportFailedException
     */
    public function assertRoom(int $bytes = 0): void
    {
        $free = @disk_free_space($this->disk()->path(''));

        if ($free !== false && $free - $bytes < $this->limits->minFreeBytes) {
            throw new ExportFailedException('disk_full', 'The server does not have enough free disk space for this export.');
        }
    }

    /**
     * Delete the files of expired exports, and files no export knows about.
     *
     * @return int How many exports expired.
     */
    public function prune(): int
    {
        $expired = DataExport::query()->where('status', ExportStatus::Completed)->where('expires_at', '<=', now())->get();

        foreach ($expired as $export) {
            $this->discard($export);
            $export->forceFill(['status' => ExportStatus::Expired, 'file_path' => null])->save();
        }

        $this->pruneOrphans();

        return $expired->count();
    }

    private function pruneOrphans(): void
    {
        $root = $this->disk()->path('');

        if (! is_dir($root)) {
            return;
        }

        $oldest = time() - $this->limits->retentionHours * 3600;

        foreach (new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS) as $entry) {
            /** @var \SplFileInfo $entry */
            $name = $entry->getFilename();

            if (str_starts_with($name, '.') || $entry->isLink() || $entry->getMTime() > $oldest) {
                continue;
            }

            $owner = (string) preg_replace('/\.(part|tmp)$/', '', $name);

            if (DataExport::query()->where('file_path', $owner)->exists()) {
                continue;
            }

            $entry->isDir() ? $this->files->deleteDirectory($entry->getPathname()) : $this->files->delete($entry->getPathname());
        }
    }

    /**
     * End exports whose worker died: nothing was heard from them for longer than one
     * statement may take.
     */
    public function failStalled(): int
    {
        $failed = 0;

        foreach (DataExport::query()->where('status', ExportStatus::Running)
            ->where('heartbeat_at', '<', now()->subSeconds($this->limits->timeoutSeconds + self::STALL_MARGIN_SECONDS))->get() as $export) {
            $failed += $this->abandon($export) ? 1 : 0;
        }

        return $failed;
    }

    /**
     * Mark a running export failed because its worker is gone.
     */
    public function abandon(DataExport $export): bool
    {
        if (! $export->finish(ExportStatus::Failed, 'worker_stopped', 'The export worker stopped before the export was complete. Start the export again.')) {
            return false;
        }

        $this->discard($export);

        return true;
    }

    private function disk(): FilesystemAdapter
    {
        return Storage::disk('exports');
    }
}
