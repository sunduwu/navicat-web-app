<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Data\Database\Import\ImportBatchResult;
use App\Data\Import\ImportLimits;
use App\Enums\ImportStatus;
use App\Exceptions\Import\ImportFailedException;
use App\Models\DataImport;
use Closure;

/**
 * Counts what a running import has read and written, saves it about once a second, and
 * stops the import when it was cancelled or passed its time.
 */
final class ImportProgress
{
    public int $rowsRead = 0;

    public int $inserted = 0;

    public int $updated = 0;

    public int $kept = 0;

    public int $bad = 0;

    public int $statements = 0;

    public int $bytesRead = 0;

    /** False when the table cannot undo what was written (MyISAM): those rows stay, and count. */
    public bool $undoable = true;

    private readonly float $started;

    private float $saved;

    /**
     * @param  Closure(): float  $clock
     */
    public function __construct(
        private readonly DataImport $import,
        private readonly ImportStorage $storage,
        private readonly ImportLimits $limits,
        private readonly Closure $clock,
        private readonly ImportStatus $status = ImportStatus::Running,
    ) {
        $this->started = $this->saved = $clock();
    }

    /**
     * @throws ImportStopped|ImportFailedException
     */
    public function row(int $bytesRead): void
    {
        $this->rowsRead++;
        $this->bytesRead = $bytesRead;
        $this->tick();
    }

    /**
     * @throws ImportStopped|ImportFailedException
     */
    public function statement(int $bytesRead): void
    {
        $this->statements++;
        $this->bytesRead = $bytesRead;
        $this->tick();
    }

    /**
     * What a failure leaves in a table that cannot undo it, as a sentence, or null.
     *
     * @param  string  $before  What the rows were written before, e.g. "it".
     */
    public function staying(string $before): ?string
    {
        $written = $this->inserted + $this->updated;

        if ($this->undoable || $written === 0) {
            return null;
        }

        return sprintf('%s written before %s %s in the table, which cannot undo them.', $written === 1 ? '1 row' : number_format($written).' rows', $before, $written === 1 ? 'stays' : 'stay');
    }

    public function written(ImportBatchResult $result): void
    {
        $this->inserted += $result->inserted;
        $this->updated += $result->updated;
        $this->kept += $result->kept;
    }

    /**
     * Nothing that was written stays.
     */
    public function undo(): void
    {
        if (! $this->undoable) {
            return;
        }

        $this->inserted = $this->updated = $this->kept = 0;
    }

    /**
     * Save the progress and see whether the import may go on.
     *
     * @throws ImportStopped|ImportFailedException
     */
    public function check(): void
    {
        $now = ($this->clock)();
        $this->saved = $now;
        $this->save();

        $state = DataImport::query()->whereKey($this->import->id)->first(['id', 'status', 'cancel_requested']);

        if ($state === null || $state->status !== $this->status || $state->cancel_requested) {
            throw new ImportStopped('Stopped.');
        }

        if ($now - $this->started > $this->limits->timeoutSeconds) {
            throw new ImportFailedException('time_limit', sprintf('The import took longer than the allowed %d minutes.', (int) ceil($this->limits->timeoutSeconds / 60)));
        }

        $this->storage->assertRoom();
    }

    public function save(): void
    {
        DataImport::query()->whereKey($this->import->id)->where('status', $this->status)->update([
            'rows_read' => $this->rowsRead,
            'rows_inserted' => $this->inserted,
            'rows_updated' => $this->updated,
            'rows_kept' => $this->kept,
            'rows_bad' => $this->bad,
            'statements_run' => $this->statements,
            'bytes_read' => $this->bytesRead,
            'heartbeat_at' => now(),
        ]);
    }

    public function seconds(): float
    {
        return ($this->clock)() - $this->started;
    }

    /**
     * Seconds the import may still take, at least one.
     */
    public function remaining(): int
    {
        return max(1, (int) floor($this->limits->timeoutSeconds - $this->seconds()));
    }

    /**
     * @throws ImportStopped|ImportFailedException
     */
    private function tick(): void
    {
        if (($this->clock)() - $this->saved >= 1.0) {
            $this->check();
        }
    }
}
