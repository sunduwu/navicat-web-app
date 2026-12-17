<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Contracts\Database\RowImportInterface;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Schema\ColumnDefinition;
use App\Data\Database\Schema\TableDefinition;
use App\Data\Import\ImportLimits;
use App\Data\Import\ImportPlan;
use App\Enums\DefaultKind;
use App\Enums\DriverFeature;
use App\Enums\DuplicateAction;
use App\Enums\ImportFormat;
use App\Enums\ImportStatus;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Exceptions\Import\ImportFailedException;
use App\Exceptions\Import\ImportRejectedException;
use App\Jobs\InspectImport;
use App\Jobs\RunImport;
use App\Models\ConnectionProfile;
use App\Models\DataImport;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Database\ConnectionConfigFactory;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Database\DatabaseMetadataService;
use App\Services\Export\ExportWorkerMonitor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Imports as the user sees them: begin, upload, inspect, start, cancel, delete. The work
 * on the file and the database happens in the worker (ImportInspector, ImportRunner).
 *
 * Callers authorize the permissions; this checks state, limits and the user's choices.
 */
final class ImportService
{
    private const LISTED = 50;

    public function __construct(
        private readonly DatabaseMetadataService $metadata,
        private readonly DatabaseConnectionManager $connections,
        private readonly ConnectionConfigFactory $configs,
        private readonly ImportStorage $storage,
        private readonly ImportLimits $limits,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{database: string, schema: string|null, table: string|null}  $target
     *
     * @throws ImportRejectedException
     * @throws DatabaseDriverException when the connection cannot be used
     */
    public function create(User $user, ConnectionProfile $profile, string $name, int $size, ImportFormat $format, array $target): DataImport
    {
        $this->metadata->ensureConnected($user, $profile);

        if ($size > $this->limits->maxFileBytes) {
            throw new ImportRejectedException('file_too_large', sprintf('A file may have at most %s MB.', number_format($this->limits->maxFileBytes / 1048576)));
        }

        $driver = $this->connections->connection($this->configs->fromProfile($profile), $profile->type->selectsDatabaseOnConnect() ? $target['database'] : null);

        if (! $driver instanceof RowImportInterface || ! $driver->capabilities()->supports(DriverFeature::DataImport)) {
            throw new ImportRejectedException('import_unsupported', 'Imports are not supported for this database engine yet.');
        }

        $target['schema'] = $profile->type->supportsSchemas() ? $target['schema'] : null;

        $import = DB::transaction(function () use ($user, $profile, $name, $size, $format, $target): DataImport {
            // Requests of one user wait for each other here, so the limit holds.
            User::query()->whereKey($user->id)->lockForUpdate()->first(['id']);

            if (DataImport::query()->where('user_id', $user->id)->unfinished()->count() >= $this->limits->maxPending) {
                throw new ImportRejectedException('too_many_imports', sprintf('You already have %d unfinished imports. Finish or cancel one first.', $this->limits->maxPending));
            }

            $import = new DataImport([
                'connection_profile_id' => $profile->id,
                'connection_name' => $profile->name,
                'name' => Str::limit($name, 250, ''),
                'format' => $format,
                'target' => $target,
                'status' => ImportStatus::Uploading,
                'file_bytes' => $size,
            ]);
            $import->user_id = $user->id;
            $import->save();

            return $import;
        });

        try {
            $this->storage->begin($import);
        } catch (ImportFailedException $exception) {
            $import->delete();

            throw new ImportRejectedException($exception->errorCode, $exception->getMessage(), 507);
        }

        $this->audit->record('import.create', $user, $this->context($import));

        return $import->refresh();
    }

    /**
     * @throws ImportRejectedException
     */
    public function append(DataImport $import, int $offset, string $bytes): DataImport
    {
        if (strlen($bytes) > $this->limits->maxPieceBytes) {
            throw new ImportRejectedException('piece_too_large', sprintf('A piece of the file may have at most %s bytes.', number_format($this->limits->maxPieceBytes)), 413);
        }

        if ($import->status !== ImportStatus::Uploading) {
            throw new ImportRejectedException('not_uploading', 'This import does not take more of its file.', 409);
        }

        try {
            $this->storage->append($import, $offset, $bytes);
        } catch (ImportFailedException $exception) {
            throw new ImportRejectedException($exception->errorCode, $exception->getMessage(), 507);
        }

        return $import->refresh();
    }

    /**
     * Read the file (again) with these options, in the worker.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws ImportRejectedException
     */
    public function inspect(DataImport $import, array $options): DataImport
    {
        $this->assertEditable($import);

        if ($import->status === ImportStatus::Uploading && $import->received_bytes < $import->file_bytes) {
            throw new ImportRejectedException('upload_incomplete', 'The file has not been uploaded completely.', 409);
        }

        // The casts encrypt them; the update stays guarded by the status.
        $import->options = ['reader' => $options];
        $updated = DataImport::query()->whereKey($import->id)->whereIn('status', [ImportStatus::Uploading, ImportStatus::Ready])->where('cancel_requested', false)
            ->update(['status' => ImportStatus::Inspecting->value, 'options' => $import->getAttributes()['options'], 'inspection' => null, 'heartbeat_at' => null]);

        if ($updated === 0) {
            throw new ImportRejectedException('busy', 'This import is being worked on. Wait for it, or cancel it.', 409);
        }

        InspectImport::dispatch($import->id);

        return $import->refresh();
    }

    /**
     * Check the choices against what the worker found, and queue the import.
     *
     * @throws ImportRejectedException
     */
    public function start(DataImport $import, ImportPlan $plan, bool $acceptNoRollback): DataImport
    {
        $inspection = $import->inspection;

        if ($import->status !== ImportStatus::Ready || ! is_array($inspection) || ($inspection['error'] ?? null) !== null) {
            throw new ImportRejectedException('not_ready', 'This import is not ready to start. Read the file first.', 409);
        }

        $reader = (array) ($import->options['reader'] ?? []);
        $plan = $import->format === ImportFormat::Sql
            ? new ImportPlan(reader: $reader)
            : $this->checked($import, $plan, $inspection, $acceptNoRollback, $reader);

        $import->options = ['reader' => $reader, 'plan' => $plan->toArray()];
        $queued = DataImport::query()->whereKey($import->id)->where('status', ImportStatus::Ready)->where('cancel_requested', false)
            ->update(['status' => ImportStatus::Queued->value, 'options' => $import->getAttributes()['options']]) > 0;

        if (! $queued) {
            throw new ImportRejectedException('not_ready', 'This import was started or cancelled in the meantime.', 409);
        }

        RunImport::dispatch($import->id);

        return $import->refresh();
    }

    /**
     * @return list<DataImport> Newest first.
     */
    public function recent(User $user): array
    {
        $this->storage->failStalled();

        return array_values(DataImport::query()->where('user_id', $user->id)->latest()->orderByDesc('id')->limit(self::LISTED)->get()->all());
    }

    /**
     * @throws ImportRejectedException
     */
    public function cancel(User $user, DataImport $import): DataImport
    {
        if ($import->status->isFinished()) {
            throw new ImportRejectedException('already_finished', 'This import has already ended.', 409);
        }

        $this->stop($import);
        $this->audit->record('import.cancel', $user, $this->context($import->refresh()));

        return $import;
    }

    /**
     * Before a connection is deleted or pointed at another server: its imports cannot go
     * on. Call it while the old settings are still saved; they reach the running ones.
     */
    public function cancelForConnection(User $user, ConnectionProfile $profile): void
    {
        foreach (DataImport::query()->where('connection_profile_id', $profile->id)->unfinished()->get() as $import) {
            $this->cancel($user, $import);
        }
    }

    /**
     * @throws ImportRejectedException
     */
    public function delete(User $user, DataImport $import): void
    {
        if (! $import->status->isFinished()) {
            throw new ImportRejectedException('still_running', 'Cancel the import before deleting it.', 409);
        }

        $this->storage->discardAll($import);
        $import->delete();
        $this->audit->record('import.delete', $user, $this->context($import));
    }

    /**
     * The path of the rejected rows.
     *
     * @throws ImportRejectedException
     */
    public function rejected(DataImport $import): string
    {
        $path = $import->rejected_path === null ? null : $this->storage->rejectedPath($import);

        if ($path === null || $import->expires_at?->isPast() !== false || ! is_file($path)) {
            throw new ImportRejectedException('expired', 'The rejected rows of this import are no longer kept.', 410);
        }

        return $path;
    }

    /**
     * @throws ImportRejectedException
     */
    private function assertEditable(DataImport $import): void
    {
        if ($import->status->isFinished()) {
            throw new ImportRejectedException('already_finished', 'This import has already ended.', 409);
        }

        if ($import->status->isWorking()) {
            throw new ImportRejectedException('busy', 'This import is being worked on. Wait for it, or cancel it.', 409);
        }
    }

    private function stop(DataImport $import): void
    {
        foreach ([ImportStatus::Uploading, ImportStatus::Ready, ImportStatus::Queued, ImportStatus::Inspecting] as $from) {
            if ($import->status === $from && $import->finish(ImportStatus::Cancelled, from: $from)) {
                DataImport::query()->whereKey($import->id)->update(['cancel_requested' => true]);
                $this->storage->discardAll($import);

                return;
            }
        }

        if ($import->status->isFinished()) {
            return;
        }

        $silent = $import->silentSeconds() >= ExportWorkerMonitor::SILENT_SECONDS;
        $import->forceFill(['cancel_requested' => true])->save();
        $this->interrupt($import);

        // Its worker is probably gone, or was busy with the statement just interrupted.
        if ($silent && $import->finish(ImportStatus::Cancelled)) {
            $this->storage->discardAll($import);
        }
    }

    /**
     * Stop the statement the worker may be waiting for. The transaction is then rolled back.
     */
    private function interrupt(DataImport $import): void
    {
        $profile = $import->loadMissing('connectionProfile')->connectionProfile;

        if ($import->session_id === null || $profile === null) {
            return;
        }

        try {
            $this->connections->connection(
                $this->configs->fromProfile($profile),
                $profile->type->selectsDatabaseOnConnect() ? $import->target['database'] : null,
            )->cancelSession($import->session_id);
        } catch (DatabaseDriverException) {
            // The worker still stops at its next batch.
        }
    }

    /**
     * @param  array<array-key, mixed>  $inspection
     * @param  array<string, mixed>  $reader
     *
     * @throws ImportRejectedException
     */
    private function checked(DataImport $import, ImportPlan $plan, array $inspection, bool $acceptNoRollback, array $reader): ImportPlan
    {
        $fields = array_column((array) ($inspection['fields'] ?? []), 'name');
        $target = $import->target;

        if (($target['table'] === null) !== ($plan->newTable !== null)) {
            throw new ImportRejectedException('invalid_plan', $target['table'] === null ? 'Describe the new table the rows go into.' : 'The rows go into an existing table.');
        }

        if ($plan->newTable !== null) {
            [$columns, $keys, $transactional, $version] = [$this->newColumns($import, $plan->newTable['definition']), [], true, null];
        } else {
            $table = (array) ($inspection['table'] ?? []);
            $columns = [];

            foreach ((array) ($table['columns'] ?? []) as $column) {
                $columns[(string) $column['name']] = ['required' => ! $column['nullable'] && ! $column['hasDefault'] && ! $column['generated'], 'generated' => (bool) $column['generated']];
            }

            [$keys, $transactional, $version] = [(array) ($table['keys'] ?? []), (bool) ($table['transactional'] ?? false), (string) ($table['version'] ?? '')];
        }

        $used = [];

        foreach ($plan->mappings as $mapping) {
            if (! in_array($mapping->field, $fields, true)) {
                throw new ImportRejectedException('invalid_mapping', sprintf('The file has no field “%s”.', Str::limit($mapping->field, 60)));
            }

            $column = $columns[$mapping->column] ?? throw new ImportRejectedException('invalid_mapping', sprintf('The table has no column “%s”.', Str::limit($mapping->column, 60)));

            if (isset($used[$mapping->column])) {
                throw new ImportRejectedException('invalid_mapping', sprintf('The column “%s” is chosen for more than one field.', $mapping->column));
            }

            if ($column['generated']) {
                throw new ImportRejectedException('invalid_mapping', sprintf('The database computes the column “%s”: it cannot be imported into.', $mapping->column));
            }

            $used[$mapping->column] = true;
        }

        $missing = array_keys(array_filter($columns, static fn (array $column, string $name): bool => $column['required'] && ! isset($used[$name]), ARRAY_FILTER_USE_BOTH));

        if ($missing !== []) {
            throw new ImportRejectedException('required_column', sprintf('These columns need a value and have no default: %s. Map a field to each of them.', implode(', ', array_map(static fn (string $name): string => '“'.$name.'”', $missing))));
        }

        if ($plan->duplicates !== DuplicateAction::Report) {
            $key = $plan->key ?? [];
            $known = array_filter($keys, static fn (mixed $candidate): bool => is_array($candidate) && count($candidate) === count($key) && array_diff($candidate, $key) === []);

            if ($key === [] || $known === [] || array_diff($key, array_keys($used)) !== []) {
                throw new ImportRejectedException('invalid_key', 'To keep or update existing rows, choose a primary or unique key of the table, and map a field to each of its columns.');
            }
        }

        if (! $transactional && ! $acceptNoRollback) {
            throw new ImportRejectedException('no_rollback', 'This table cannot undo the rows written (its engine has no transactions): a failed import leaves the rows it wrote. Confirm that this is acceptable.');
        }

        return new ImportPlan(
            mappings: $plan->mappings,
            tableVersion: $version,
            newTable: $plan->newTable,
            duplicates: $plan->duplicates,
            key: $plan->duplicates === DuplicateAction::Report ? null : $plan->key,
            skipBadRows: $plan->skipBadRows,
            maxBadRows: $plan->maxBadRows,
            dateOrder: $plan->dateOrder,
            reader: $reader,
        );
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, array{required: bool, generated: bool}>
     *
     * @throws ImportRejectedException
     */
    private function newColumns(DataImport $import, array $definition): array
    {
        try {
            $table = TableDefinition::fromArray($definition, new TableReference('import', $import->target['schema'], $import->target['database']));
        } catch (SchemaChangeRejectedException $exception) {
            throw new ImportRejectedException('invalid_plan', $exception->getMessage());
        }

        $columns = [];

        foreach ($table->columns as $column) {
            $columns[$column->name] = [
                'required' => self::required($column),
                'generated' => $column->generationExpression !== null,
            ];
        }

        return $columns;
    }

    private static function required(ColumnDefinition $column): bool
    {
        return ! $column->nullable && ! $column->autoIncrement && $column->generationExpression === null && $column->default->kind === DefaultKind::None;
    }

    /**
     * @return array<string, scalar|null>
     */
    private function context(DataImport $import): array
    {
        return [
            'import_id' => $import->id,
            'connection_id' => $import->connection_profile_id,
            'database' => $import->target['database'],
            'schema' => $import->target['schema'],
            'table' => $import->target['table'],
            'format' => $import->format->value,
            'bytes' => $import->file_bytes,
            'status' => $import->status->value,
        ];
    }
}
