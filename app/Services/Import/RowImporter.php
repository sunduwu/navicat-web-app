<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\RowImportInterface;
use App\Data\Database\Export\RawBytes;
use App\Data\Database\Import\ImportColumn;
use App\Data\Database\Import\ImportTable;
use App\Data\Database\Import\ImportWrite;
use App\Data\Import\ImportLimits;
use App\Data\Import\ImportPlan;
use App\Data\Import\ImportRecord;
use App\Data\Import\MissingValue;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\RowRejectedException;
use App\Exceptions\Import\ImportFailedException;
use App\Exceptions\Import\ValueRejected;
use App\Models\DataImport;
use App\Services\Import\Readers\RecordReader;

/**
 * Writes the records of a file into a table, in one transaction: converted, in batches,
 * with each bad row reported. Either everything that is not a bad row stays, or nothing.
 * A table that cannot undo rows (MyISAM) keeps what was written: when bad rows mean
 * nothing should be kept, writing stops at the first one, and the rows before it are
 * reported as staying.
 */
final class RowImporter
{
    /** Bad rows after which an import that keeps nothing stops reading. */
    public const STOP_AFTER = 100;

    private const NAMED_FIELDS = 10;

    /** @var list<array{position: int, column: string|null, reason: string}> */
    private array $badRows = [];

    /** @var array<string, true> Fields not in the inspection. */
    private array $unknown = [];

    private int $unknownRecords = 0;

    public function __construct(private readonly ReaderFactory $readers, private readonly ImportStorage $storage) {}

    /**
     * @param  list<string>  $fields  Of the inspection.
     *
     * @throws ImportFailedException|ImportStopped|DatabaseDriverException
     */
    public function import(DataImport $import, ImportPlan $plan, DatabaseDriverInterface&RowImportInterface $driver, ImportTable $table, array $fields, ImportProgress $progress, int $timeoutSeconds): RowImportOutcome
    {
        $this->badRows = [];
        $this->unknown = [];
        $this->unknownRecords = 0;
        $known = array_fill_keys($fields, true);
        $columns = [];

        foreach ($plan->mappings as $mapping) {
            $columns[$mapping->field] = $table->column($mapping->column)
                ?? throw new ImportFailedException('table_changed', sprintf('The column “%s” is no longer in the table. Start the import again.', $mapping->column));
        }

        $converter = new CellConverter($driver->type(), $plan->dateOrder);
        $rejected = new RejectedRows($this->storage->rejectedPath($import), $fields);
        $reader = $this->readers->make($import->format, $plan->reader, $this->storage->tempDirectory($import));
        $outcome = null;
        $progress->undoable = $table->transactional;

        try {
            $reader->open($this->storage->path($import));
            $driver->beginImport(new ImportWrite($table, array_values(array_map(static fn (ImportColumn $column): string => $column->name, $columns)), $plan->duplicates, $plan->key, $timeoutSeconds));
            $outcome = $this->write($reader, $driver, $plan, $columns, $known, $converter, $rejected, $progress);
            // Before the commit: a file that cannot be saved fails an import that kept nothing.
            $rejected->close();

            if ($outcome === null) {
                $progress->check();
                $driver->commitImport();
            } else {
                $driver->rollBackImport();
                $progress->undo();
            }
        } catch (\Throwable $exception) {
            $progress->undo();
            $rejected->abort();

            throw $exception;
        } finally {
            $reader->close();
            $driver->endImport();
        }

        return new RowImportOutcome(
            $outcome === null ? null : $outcome[0],
            $outcome === null ? null : $outcome[1],
            $this->badRows,
            $this->warnings(),
            $rejected->written(),
        );
    }

    /**
     * @param  array<string, ImportColumn>  $columns  By field.
     * @param  array<array-key, true>  $known
     * @return array{string, string}|null The code and message that end the import without keeping anything.
     *
     * @throws ImportFailedException|ImportStopped|DatabaseDriverException
     */
    private function write(RecordReader $reader, DatabaseDriverInterface&RowImportInterface $driver, ImportPlan $plan, array $columns, array $known, CellConverter $converter, RejectedRows $rejected, ImportProgress $progress): ?array
    {
        $size = max(1, $driver->maxBatchRows());
        $batch = [];
        $records = [];
        // A table that cannot undo rows gets none after a bad row, when bad rows keep nothing.
        $stopsWriting = ! $progress->undoable && ! $plan->skipBadRows;

        foreach ($reader->records() as $record) {
            $progress->row($reader->bytesRead());
            $this->notice($record, $known);
            $row = $this->row($record, $columns, $converter, $rejected, $progress);

            if ($stopsWriting && $progress->bad > 0) {
                $batch = $records = []; // only checked from now on
            } elseif ($row !== null) {
                $batch[] = $row;
                $records[] = $record;
            }

            if (count($batch) >= $size) {
                $this->flush($driver, $batch, $records, $rejected, $progress, $stopsWriting);
                $batch = $records = [];
                $progress->check();
            }

            if ($ended = $this->ended($plan, $progress)) {
                return $ended;
            }
        }

        $this->flush($driver, $batch, $records, $rejected, $progress, $stopsWriting);

        return $this->ended($plan, $progress) ?? ($progress->bad > 0 && ! $plan->skipBadRows ? $this->nothingKept($progress, false) : null);
    }

    /**
     * @param  array<string, ImportColumn>  $columns
     * @return list<string|int|bool|RawBytes|MissingValue|null>|null Null for a bad row.
     *
     * @throws ImportFailedException
     */
    private function row(ImportRecord $record, array $columns, CellConverter $converter, RejectedRows $rejected, ImportProgress $progress): ?array
    {
        if ($record->error !== null) {
            $this->bad($record, null, $record->error, $rejected, $progress);

            return null;
        }

        $row = [];

        foreach ($columns as $field => $column) {
            if (! array_key_exists($field, $record->values)) {
                $row[] = MissingValue::Value;

                continue;
            }

            try {
                $row[] = $converter->convert($record->values[$field], $column);
            } catch (ValueRejected $rejection) {
                $this->bad($record, $column->name, $rejection->getMessage(), $rejected, $progress);

                return null;
            }
        }

        return $row;
    }

    /**
     * @param  list<list<string|int|bool|RawBytes|MissingValue|null>>  $batch
     * @param  list<ImportRecord>  $records
     *
     * @throws ImportFailedException|DatabaseDriverException
     */
    private function flush(DatabaseDriverInterface&RowImportInterface $driver, array $batch, array $records, RejectedRows $rejected, ImportProgress $progress, bool $stopsWriting): void
    {
        if ($batch === []) {
            return;
        }

        try {
            $progress->written($driver->insertRows($batch));

            return;
        } catch (RowRejectedException $exception) {
            if (count($batch) === 1) {
                $this->bad($records[0], null, $exception->getMessage(), $rejected, $progress);

                return;
            }
        }

        // One of them is bad: find which, one row at a time.
        foreach ($batch as $index => $row) {
            if ($stopsWriting && $progress->bad > 0) {
                return; // the rest of the batch is not written
            }

            try {
                $progress->written($driver->insertRows([$row]));
            } catch (RowRejectedException $exception) {
                $this->bad($records[$index], null, $exception->getMessage(), $rejected, $progress);
            }
        }
    }

    /**
     * @throws ImportFailedException
     */
    private function bad(ImportRecord $record, ?string $column, string $reason, RejectedRows $rejected, ImportProgress $progress): void
    {
        $progress->bad++;
        $rejected->add($record, $reason);

        if (count($this->badRows) < ImportLimits::MAX_REPORTED) {
            $this->badRows[] = ['position' => $record->position, 'column' => $column, 'reason' => $reason];
        }
    }

    /**
     * @return array{string, string}|null
     */
    private function ended(ImportPlan $plan, ImportProgress $progress): ?array
    {
        if ($plan->skipBadRows && $progress->bad > $plan->maxBadRows) {
            $staying = $progress->staying('them');

            return ['too_many_bad_rows', $staying === null
                ? sprintf('There were more than %s bad rows, the most you allowed, so nothing was imported.', number_format($plan->maxBadRows))
                : sprintf('There were more than %s bad rows, the most you allowed. %s', number_format($plan->maxBadRows), $staying)];
        }

        if (! $plan->skipBadRows && $progress->bad >= self::STOP_AFTER) {
            return $this->nothingKept($progress, true);
        }

        return null;
    }

    /**
     * @return array{string, string}
     */
    private function nothingKept(ImportProgress $progress, bool $stopped): array
    {
        $bad = $progress->bad;
        $staying = $progress->staying($bad === 1 ? 'it' : 'the first of them');

        if ($staying !== null) {
            return ['bad_rows', sprintf('%s could not be imported. %s Correct %s, and import the rest again.', $stopped ? sprintf('At least %d rows', $bad) : ($bad === 1 ? '1 row' : number_format($bad).' rows'), $staying, $bad === 1 ? 'it' : 'them')];
        }

        return ['bad_rows', $stopped
            ? sprintf('Reading stopped after %d bad rows: at least %d rows could not be imported, so nothing was imported. Correct them, or choose to skip bad rows.', $bad, $bad)
            : sprintf('%s could not be imported, so nothing was imported. Correct %s, or choose to skip bad rows.', $bad === 1 ? '1 row' : number_format($bad).' rows', $bad === 1 ? 'it' : 'them')];
    }

    /**
     * @param  array<array-key, true>  $known
     */
    private function notice(ImportRecord $record, array $known): void
    {
        $new = false;

        foreach (array_keys($record->values) as $field) {
            if (! isset($known[$field])) {
                $new = true;

                if (count($this->unknown) < self::NAMED_FIELDS) {
                    $this->unknown[(string) $field] = true;
                }
            }
        }

        $this->unknownRecords += $new ? 1 : 0;
    }

    /**
     * @return list<string>
     */
    private function warnings(): array
    {
        if ($this->unknownRecords === 0) {
            return [];
        }

        $names = implode(', ', array_map(static fn (string $name): string => '“'.mb_strimwidth($name, 0, 60, '…', 'UTF-8').'”', array_keys($this->unknown)));

        return [$this->unknownRecords === 1
            ? "1 record has a field that was not in the inspected rows, and was not imported: {$names}."
            : number_format($this->unknownRecords)." records have fields that were not in the inspected rows, and were not imported: {$names}."];
    }
}
