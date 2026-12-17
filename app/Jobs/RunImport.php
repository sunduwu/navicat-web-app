<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\DataImport;
use App\Services\Export\ExportWorkerMonitor;
use App\Services\Import\ImportRunner;
use App\Services\Import\ImportStorage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs one import. The payload holds nothing but its id.
 */
class RunImport implements ShouldQueue
{
    use Queueable;

    /** An import is never repeated on its own: the user starts it again. */
    public int $tries = 1;

    public function __construct(public readonly string $importId)
    {
        $this->onConnection(ExportWorkerMonitor::QUEUE_CONNECTION);
        $this->onQueue('exports');
    }

    public function handle(ImportRunner $runner, ImportStorage $storage): void
    {
        $storage->failStalled();
        $storage->prune();
        $runner->run($this->importId);
    }

    /**
     * The queue gave up, for example because the worker died while it ran the job.
     */
    public function failed(?Throwable $exception): void
    {
        $import = DataImport::query()->find($this->importId);

        if ($import !== null) {
            app(ImportStorage::class)->abandon($import);
        }
    }
}
