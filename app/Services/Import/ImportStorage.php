<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Data\Import\ImportLimits;
use App\Enums\ImportStatus;
use App\Exceptions\Import\ImportFailedException;
use App\Exceptions\Import\ImportRejectedException;
use App\Models\DataImport;
use FilesystemIterator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The files of imports on their private disk: "<random>" the uploaded file, "….tmp" the
 * worker's intermediate files, "….rejected.csv" the rows that were not imported.
 */
final readonly class ImportStorage
{
    /** Added to the time limit before a silent import counts as dead. */
    private const STALL_MARGIN_SECONDS = 120;

    public function __construct(private ImportLimits $limits, private Filesystem $files) {}

    /**
     * Make the empty file that the pieces are added to.
     *
     * @throws ImportFailedException
     */
    public function begin(DataImport $import): void
    {
        $this->files->ensureDirectoryExists($this->disk()->path(''));
        $this->assertRoom($import->file_bytes);
        $import->forceFill(['file_path' => Str::random(40)])->save();
        $this->files->put($this->path($import), '');
    }

    /**
     * Add a piece at its place. One that is there already is ignored, so the browser can
     * send a piece again when it got no answer.
     *
     * @return int The bytes received so far.
     *
     * @phpstan-impure
     *
     * @throws ImportRejectedException|ImportFailedException
     */
    public function append(DataImport $import, int $offset, string $bytes): int
    {
        $file = @fopen($this->path($import), 'r+b');

        if ($file === false) {
            throw new ImportRejectedException('upload_gone', 'The uploaded file is no longer there. Start the import again.', 409);
        }

        try {
            flock($file, LOCK_EX);
            fseek($file, 0, SEEK_END);
            $size = max(0, (int) ftell($file));
            $end = $offset + strlen($bytes);

            if ($end > $import->file_bytes) {
                throw new ImportRejectedException('upload_too_long', 'The upload is larger than the file that was announced.');
            }

            if ($end <= $size) {
                return $size;
            }

            if ($offset !== $size) {
                throw new ImportRejectedException('upload_offset', sprintf('The next piece must start at byte %d.', $size), 409);
            }

            $this->assertRoom(strlen($bytes));

            if (@fwrite($file, $bytes) !== strlen($bytes) || ! fflush($file)) {
                ftruncate($file, $size);

                throw new ImportFailedException('disk_write_failed', 'The uploaded file could not be saved.');
            }

            DataImport::query()->whereKey($import->id)->update(['received_bytes' => $end]);

            return $end;
        } finally {
            fclose($file);
        }
    }

    public function path(DataImport $import): string
    {
        return $this->disk()->path((string) $import->file_path);
    }

    /**
     * A directory for the worker's intermediate files.
     */
    public function tempDirectory(DataImport $import): string
    {
        $directory = $this->path($import).'.tmp';
        $this->files->ensureDirectoryExists($directory);

        return $directory;
    }

    public function rejectedPath(DataImport $import): string
    {
        return $this->path($import).'.rejected.csv';
    }

    /**
     * Remove the worker's intermediate files; the uploaded file stays.
     */
    public function discardTemporary(DataImport $import): void
    {
        if ($import->file_path !== null) {
            $this->files->deleteDirectory($this->path($import).'.tmp');
        }
    }

    /**
     * Remove the uploaded file. The rejected rows stay for the user.
     */
    public function discard(DataImport $import): void
    {
        if ($import->file_path === null) {
            return;
        }

        $this->files->deleteDirectory($this->path($import).'.tmp');
        $this->files->delete($this->path($import));
    }

    public function discardAll(DataImport $import): void
    {
        if ($import->file_path === null) {
            return;
        }

        $this->discard($import);
        $this->files->delete($this->rejectedPath($import));
    }

    /**
     * @param  int  $bytes  About to be written.
     *
     * @throws ImportFailedException
     */
    public function assertRoom(int $bytes = 0): void
    {
        $free = @disk_free_space($this->disk()->path(''));

        if ($free !== false && $free - $bytes < $this->limits->minFreeBytes) {
            throw new ImportFailedException('disk_full', 'The server does not have enough free disk space for this import.');
        }
    }

    /**
     * End imports whose worker died: nothing was heard from them for longer than one
     * statement may take.
     */
    public function failStalled(): int
    {
        $failed = 0;

        foreach (DataImport::query()->whereIn('status', [ImportStatus::Running, ImportStatus::Inspecting])
            ->where('heartbeat_at', '<', now()->subSeconds($this->limits->timeoutSeconds + self::STALL_MARGIN_SECONDS))->get() as $import) {
            $failed += $this->abandon($import) ? 1 : 0;
        }

        return $failed;
    }

    /**
     * Mark an import failed because its worker is gone.
     */
    public function abandon(DataImport $import): bool
    {
        if (! $import->finish(ImportStatus::Failed, 'worker_stopped', 'The worker stopped before the import was complete. Check the table, then start the import again.')) {
            return false;
        }

        $this->discardAll($import);

        return true;
    }

    /**
     * Delete rejected rows past their time, uploads nobody started, and files no import
     * knows about.
     *
     * @return int How many imports were cleaned up.
     */
    public function prune(): int
    {
        $count = 0;

        foreach (DataImport::query()->whereNotNull('rejected_path')->where('expires_at', '<=', now())->get() as $import) {
            $this->discardAll($import);
            $import->forceFill(['rejected_path' => null])->save();
            $count++;
        }

        $forgotten = DataImport::query()->where('updated_at', '<=', now()->subHours($this->limits->retentionHours))
            ->where(static fn (Builder $query) => $query->whereIn('status', [ImportStatus::Uploading, ImportStatus::Ready])
                ->orWhere(static fn (Builder $waiting) => $waiting->where('status', ImportStatus::Inspecting)->whereNull('heartbeat_at')))
            ->get();

        foreach ($forgotten as $import) {
            if ($import->finish(ImportStatus::Cancelled, 'abandoned', 'The import was not started in time, so its file was deleted.')) {
                $this->discardAll($import);
                $count++;
            }
        }

        $this->pruneOrphans();

        return $count;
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

            $owner = (string) preg_replace('/\.(tmp|rejected\.csv)$/', '', $name);
            $owners = DataImport::query()->where('file_path', $owner);

            // A finished import has nothing but its rejected rows.
            if ((clone $owners)->unfinished()->exists() || (str_ends_with($name, '.rejected.csv') && $owners->whereNotNull('rejected_path')->exists())) {
                continue;
            }

            $entry->isDir() ? $this->files->deleteDirectory($entry->getPathname()) : $this->files->delete($entry->getPathname());
        }
    }

    private function disk(): FilesystemAdapter
    {
        return Storage::disk('imports');
    }
}
