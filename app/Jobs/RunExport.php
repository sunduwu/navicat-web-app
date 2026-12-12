<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\DataExport;
use App\Services\Export\ExportRunner;
use App\Services\Export\ExportStorage;
use App\Services\Export\ExportWorkerMonitor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs one export. The payload holds nothing but its id.
 */
class RunExport implements ShouldQueue
{
    use Queueable;

    /** An export is never repeated on its own: the user starts it again. */
    public int $tries = 1;

    public function __construct(public readonly string $exportId)
    {
        $this->onConnection(ExportWorkerMonitor::QUEUE_CONNECTION);
        $this->onQueue('exports');
    }

    public function handle(ExportRunner $runner, ExportStorage $storage): void
    {
        $storage->failStalled();
        $storage->prune();
        $runner->run($this->exportId);
    }

    /**
     * The queue gave up, for example because the worker died while it ran the job.
     */
    public function failed(?Throwable $exception): void
    {
        $export = DataExport::query()->find($this->exportId);

        if ($export !== null) {
            app(ExportStorage::class)->abandon($export);
        }
    }
}
