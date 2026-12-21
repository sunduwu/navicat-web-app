<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\DatabaseRestore;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\RestoreRunner;
use App\Services\Export\ExportWorkerMonitor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs one restore (Phase 9B). The payload holds nothing but its id.
 */
class RunRestore implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $restoreId)
    {
        $this->onConnection(ExportWorkerMonitor::QUEUE_CONNECTION);
        $this->onQueue('backups');
    }

    public function handle(RestoreRunner $runner, BackupRunner $backups): void
    {
        $backups->failStalled();
        $runner->failStalled();
        $runner->run($this->restoreId);
    }

    public function failed(?Throwable $exception): void
    {
        $restore = DatabaseRestore::query()->find($this->restoreId);

        if ($restore !== null) {
            app(RestoreRunner::class)->abandon($restore);
        }
    }
}
