<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Data\Export\ExportLimits;
use App\Enums\ExportStatus;
use App\Exceptions\Export\ExportFailedException;
use App\Models\DataExport;
use App\Services\Export\Writers\RowWriter;
use Closure;

/**
 * Counts what a running export has written, saves it about once a second, and stops the
 * export when it was cancelled or passed a limit.
 */
final class ExportProgress
{
    private int $rows = 0;

    private int $tables = 0;

    /** Bytes of the files already finished. */
    private int $finishedBytes = 0;

    private ?RowWriter $writer = null;

    private readonly float $started;

    private float $saved;

    /**
     * @param  Closure(): float  $clock
     */
    public function __construct(
        private readonly DataExport $export,
        private readonly ExportStorage $storage,
        private readonly ExportLimits $limits,
        private readonly Closure $clock,
    ) {
        $this->started = $this->saved = $clock();
    }

    public function startFile(RowWriter $writer): void
    {
        $this->writer = $writer;
    }

    public function endFile(): void
    {
        $this->finishedBytes += $this->writer?->bytesWritten() ?? 0;
        $this->writer = null;
    }

    /**
     * @throws ExportStopped|ExportFailedException
     */
    public function row(): void
    {
        $this->rows++;

        if ($this->bytes() > $this->limits->maxFileBytes) {
            $this->tooLarge();
        }

        if (($this->clock)() - $this->saved >= 1.0) {
            $this->check();
        }
    }

    /**
     * @throws ExportStopped|ExportFailedException
     */
    public function tableDone(): void
    {
        $this->tables++;
        $this->check();
    }

    /**
     * Save the progress and see whether the export may go on.
     *
     * @throws ExportStopped|ExportFailedException
     */
    public function check(): void
    {
        $now = ($this->clock)();
        $this->saved = $now;
        $this->save();

        $state = DataExport::query()->whereKey($this->export->id)->first(['id', 'status', 'cancel_requested']);

        if ($state === null || $state->status !== ExportStatus::Running || $state->cancel_requested) {
            throw new ExportStopped('Stopped.');
        }

        if ($now - $this->started > $this->limits->timeoutSeconds) {
            throw new ExportFailedException('time_limit', sprintf('The export took longer than the allowed %d minutes.', (int) ceil($this->limits->timeoutSeconds / 60)));
        }

        if ($this->bytes() > $this->limits->maxFileBytes) {
            $this->tooLarge();
        }

        $this->storage->assertRoom();
    }

    /**
     * @param  int|null  $bytes  Of the finished file, when it differs from what was written.
     */
    public function save(?int $bytes = null): void
    {
        DataExport::query()->whereKey($this->export->id)->where('status', ExportStatus::Running)->update([
            'rows_written' => $this->rows,
            'tables_done' => $this->tables,
            'bytes_written' => $bytes ?? $this->bytes(),
            'heartbeat_at' => now(),
        ]);
    }

    public function bytes(): int
    {
        return $this->finishedBytes + ($this->writer?->bytesWritten() ?? 0);
    }

    public function seconds(): float
    {
        return ($this->clock)() - $this->started;
    }

    private function tooLarge(): never
    {
        throw new ExportFailedException('file_too_large', sprintf('The export is larger than the allowed %s MB.', number_format($this->limits->maxFileBytes / 1048576)));
    }
}
