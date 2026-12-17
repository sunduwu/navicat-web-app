<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\DataImport;
use App\Services\Export\ExportWorkerMonitor;
use App\Services\Import\ImportInspector;
use App\Services\Import\ImportStorage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Reads the start of an uploaded file for the wizard. The payload holds nothing but the
 * import's id.
 */
class InspectImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $importId)
    {
        $this->onConnection(ExportWorkerMonitor::QUEUE_CONNECTION);
        $this->onQueue('exports');
    }

    public function handle(ImportInspector $inspector, ImportStorage $storage): void
    {
        $storage->failStalled();
        $storage->prune();
        $inspector->inspect($this->importId);
    }

    /**
     * The queue gave up, for example because the worker died while it read the file.
     */
    public function failed(?Throwable $exception): void
    {
        $import = DataImport::query()->find($this->importId);

        if ($import !== null) {
            app(ImportStorage::class)->abandon($import);
        }
    }
}
