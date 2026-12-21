<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\DatabaseBackup;
use App\Services\Backup\BackupRunner;
use App\Services\Export\ExportWorkerMonitor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs one backup (Phase 9B). The payload holds nothing but its id.
 */
class RunBackup implements ShouldQueue
{
    use Queueable;

    /** A backup is never repeated on its own. */
    public int $tries = 1;

    public function __construct(public readonly string $backupId)
    {
        $this->onConnection(ExportWorkerMonitor::QUEUE_CONNECTION);
        $this->onQueue('backups');
    }

    public function handle(BackupRunner $runner): void
    {
        $runner->failStalled();
        $runner->run($this->backupId);
    }

    /**
     * The queue gave up, for example because the worker died while it ran the job.
     */
    public function failed(?Throwable $exception): void
    {
        $backup = DatabaseBackup::query()->find($this->backupId);

        if ($backup !== null) {
            app(BackupRunner::class)->abandon($backup);
        }
    }
}
