<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Data\Database\Records\TableShape;
use App\Data\Export\ExportLimits;
use App\Data\Export\ExportSource;
use App\Data\Export\NewExport;
use App\Enums\ExportSourceKind;
use App\Enums\ExportStatus;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\DataRequestRejectedException;
use App\Exceptions\Export\ExportRejectedException;
use App\Jobs\RunExport;
use App\Models\ConnectionProfile;
use App\Models\DataExport;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Database\ConnectionConfigFactory;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Database\DatabaseMetadataService;
use App\Services\Database\ExplorerCatalog;
use App\Services\Database\TableDataService;
use App\Support\Sql\SqlDialect;
use App\Support\Sql\SqlSplitter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What users do with exports: start, list, cancel, download and delete them. The work
 * itself happens in ExportRunner, in a queue worker.
 *
 * Callers authorize the profile ("use"), data.export, and sql.execute for a query.
 */
final class ExportService
{
    private const LISTED = 50;

    public function __construct(
        private readonly TableDataService $tables,
        private readonly ExplorerCatalog $catalog,
        private readonly DatabaseMetadataService $metadata,
        private readonly DatabaseConnectionManager $connections,
        private readonly ConnectionConfigFactory $configs,
        private readonly ExportStorage $storage,
        private readonly ExportLimits $limits,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Check the request against the live database and queue it.
     *
     * @throws ExportRejectedException
     * @throws DatabaseDriverException when the connection cannot be used
     */
    public function create(User $user, ConnectionProfile $profile, NewExport $new): DataExport
    {
        if ($new->kind === ExportSourceKind::Query && ! $profile->type->runsReadOnlyQueries()) {
            throw new ExportRejectedException('query_export_unsupported', sprintf('%s cannot run a statement in read-only mode, so query results cannot be exported. Export the tables instead.', $profile->type->label()));
        }

        $this->metadata->ensureConnected($user, $profile);
        $sourceData = $new->source;

        if ($new->kind === ExportSourceKind::Query) {
            $sourceData['sql'] = $this->onlyStatement($profile, (string) $sourceData['sql']);
        }

        $source = ExportSource::fromArray($new->kind, $sourceData);
        $estimate = match ($new->kind) {
            ExportSourceKind::Query => null,
            ExportSourceKind::Tables => $this->checkTables($user, $profile, $source),
            ExportSourceKind::Table, ExportSourceKind::Rows => $this->checkTable($user, $profile, $source),
        };

        $export = DB::transaction(function () use ($user, $profile, $new, $source, $sourceData, $estimate): DataExport {
            // Requests of one user wait for each other here, so the limit holds.
            User::query()->whereKey($user->id)->lockForUpdate()->first(['id']);

            if (DataExport::query()->where('user_id', $user->id)->pending()->count() >= $this->limits->maxPending) {
                throw new ExportRejectedException('too_many_exports', sprintf('You already have %d exports waiting or running. Wait for one to finish, or cancel one.', $this->limits->maxPending));
            }

            $export = new DataExport([
                'connection_profile_id' => $profile->id,
                'connection_name' => $profile->name,
                'name' => Str::limit($new->name ?? match ($new->kind) {
                    ExportSourceKind::Query => 'query',
                    ExportSourceKind::Tables => $source->tables[0]->schema ?? $source->database ?? 'tables',
                    default => $source->tables[0]->name,
                }, 250, ''),
                'format' => $new->format,
                'source_kind' => $new->kind,
                'source' => $sourceData,
                'options' => $new->options,
                'status' => ExportStatus::Queued,
                'tables_total' => max(1, count($source->tables)),
                'rows_estimate' => $estimate,
            ]);
            $export->user_id = $user->id;
            $export->save();
            RunExport::dispatch($export->id);

            return $export;
        });

        $this->audit->record('export.create', $user, $this->context($export) + [
            'database' => $source->database,
            'schema' => $source->tables[0]->schema ?? null,
            'tables' => $source->tables === [] ? null : Str::limit(implode(', ', array_column($source->tables, 'name')), 1000),
            'sql_sha256' => $source->sql === null ? null : hash('sha256', $source->sql),
        ]);

        return $export->refresh();
    }

    /**
     * @return list<DataExport> Newest first.
     */
    public function recent(User $user): array
    {
        $this->storage->failStalled();

        return array_values(DataExport::query()->where('user_id', $user->id)->latest()->orderByDesc('id')->limit(self::LISTED)->get()->all());
    }

    /**
     * @throws ExportRejectedException
     */
    public function cancel(User $user, DataExport $export): DataExport
    {
        if ($export->status->isFinished()) {
            throw new ExportRejectedException('already_finished', 'This export has already ended.', 409);
        }

        $this->stop($export);
        $this->audit->record('export.cancel', $user, $this->context($export));

        return $export->refresh();
    }

    /**
     * Before a connection is deleted or pointed at another server: its exports cannot go
     * on. Call it while the old settings are still saved; they reach the running ones.
     */
    public function cancelForConnection(User $user, ConnectionProfile $profile): void
    {
        foreach (DataExport::query()->where('connection_profile_id', $profile->id)->pending()->get() as $export) {
            $this->cancel($user, $export);
        }
    }

    /**
     * The path of the finished file.
     *
     * @throws ExportRejectedException
     */
    public function download(User $user, DataExport $export): string
    {
        if ($export->status === ExportStatus::Expired || ($export->status === ExportStatus::Completed && ($export->expires_at?->isPast() === true || ! $this->storage->exists($export)))) {
            throw new ExportRejectedException('expired', 'The file of this export has been deleted. Start the export again.', 410);
        }

        if ($export->status !== ExportStatus::Completed) {
            throw new ExportRejectedException('not_ready', 'This export has no file to download.', 409);
        }

        $this->audit->record('export.download', $user, $this->context($export));

        return $this->storage->path($export);
    }

    /**
     * @throws ExportRejectedException
     */
    public function delete(User $user, DataExport $export): void
    {
        if (! $export->status->isFinished()) {
            throw new ExportRejectedException('still_running', 'Cancel the export before deleting it.', 409);
        }

        $this->storage->discard($export);
        $export->delete();
        $this->audit->record('export.delete', $user, $this->context($export));
    }

    private function stop(DataExport $export): void
    {
        if ($export->finish(ExportStatus::Cancelled, from: ExportStatus::Queued) || $export->status->isFinished()) {
            return;
        }

        $silent = $export->silentSeconds() >= ExportWorkerMonitor::SILENT_SECONDS;
        $export->forceFill(['cancel_requested' => true])->save();
        $this->interrupt($export);

        // Its worker is probably gone, or was busy with the statement just interrupted.
        if ($silent && $export->finish(ExportStatus::Cancelled)) {
            $this->storage->discard($export);
        }
    }

    /**
     * Stop the statement the worker may be waiting for. Without this it would only see
     * the request when the next row arrives.
     */
    private function interrupt(DataExport $export): void
    {
        $profile = $export->loadMissing('connectionProfile')->connectionProfile;

        if ($export->session_id === null || $profile === null) {
            return;
        }

        try {
            $database = $export->source['database'] ?? null;
            $this->connections->connection(
                $this->configs->fromProfile($profile),
                is_string($database) && $profile->type->selectsDatabaseOnConnect() ? $database : null,
            )->cancelSession($export->session_id);
        } catch (DatabaseDriverException) {
            // The worker still stops at its next row.
        }
    }

    /**
     * @throws ExportRejectedException
     */
    private function onlyStatement(ConnectionProfile $profile, string $sql): string
    {
        $statements = (new SqlSplitter(SqlDialect::for($profile->type)))->split($sql);

        if (count($statements) !== 1) {
            throw new ExportRejectedException('one_statement_only', sprintf('An export runs exactly one SQL statement; this has %d.', count($statements)));
        }

        return $statements[0]->sql;
    }

    /**
     * @return int|null The estimated number of rows.
     *
     * @throws ExportRejectedException
     * @throws DatabaseDriverException
     */
    private function checkTable(User $user, ConnectionProfile $profile, ExportSource $source): ?int
    {
        $rows = count($source->keys);

        if ($rows > $this->limits->maxSelectedRows) {
            throw new ExportRejectedException('too_many_rows', sprintf('At most %s selected rows can be exported at once.', number_format($this->limits->maxSelectedRows)));
        }

        try {
            $shape = $this->tables->describe($user, $profile, $source->tables[0]);
        } catch (DataRequestRejectedException $exception) {
            throw new ExportRejectedException('unknown_table', $exception->getMessage());
        }

        $request = $source->request;
        $this->checkColumns($shape, [
            ...$request->columns ?? [],
            ...array_column($request->orderBy, 'column'),
            ...array_column($request->filter->conditions ?? [], 'column'),
        ]);

        if ($source->kind === ExportSourceKind::Rows) {
            $this->checkKeys($shape, $source->keys);

            return $rows;
        }

        return $request->filter === null && $request->searchText() === null ? $shape->rowEstimate : null;
    }

    /**
     * @param  list<string>  $names
     *
     * @throws ExportRejectedException
     */
    private function checkColumns(TableShape $shape, array $names): void
    {
        foreach ($names as $name) {
            if ($shape->column($name) === null) {
                throw new ExportRejectedException('unknown_column', sprintf('"%s" has no column "%s". Refresh the table and try again.', $shape->table->name, $name));
            }
        }
    }

    /**
     * @param  list<array<string, scalar>>  $keys
     *
     * @throws ExportRejectedException
     */
    private function checkKeys(TableShape $shape, array $keys): void
    {
        if ($shape->key === null) {
            throw new ExportRejectedException('no_row_key', 'This table has no primary key or unique key on NOT NULL columns, so the selected rows cannot be found again.');
        }

        foreach ($keys as $key) {
            if (count($key) !== count($shape->key) || array_diff($shape->key, array_keys($key)) !== []) {
                throw new ExportRejectedException('invalid_keys', sprintf('The rows must be identified by %s. Refresh the table and try again.', implode(', ', $shape->key)));
            }
        }
    }

    /**
     * Only the object list is read, not every table's structure.
     *
     * @return int|null The estimated number of rows.
     *
     * @throws ExportRejectedException
     * @throws DatabaseDriverException
     */
    private function checkTables(User $user, ConnectionProfile $profile, ExportSource $source): ?int
    {
        if (count($source->tables) > $this->limits->maxTables) {
            throw new ExportRejectedException('too_many_tables', sprintf('At most %d tables can be exported at once.', $this->limits->maxTables));
        }

        $schema = $profile->type->supportsSchemas() ? $source->tables[0]->schema : null;
        $missing = null;

        foreach ([false, true] as $refresh) {
            $estimates = array_column($this->catalog->objects($user, $profile, (string) $source->database, $schema, $refresh), 'rowEstimate', 'name');
            $missing = null;
            $total = 0;

            foreach ($source->tables as $table) {
                if (! array_key_exists($table->name, $estimates)) {
                    $missing = $table->name;

                    continue 2;
                }

                $estimate = $estimates[$table->name];
                $total = is_int($estimate) && $total !== null ? $total + $estimate : null;
            }

            return $total;
        }

        throw new ExportRejectedException('unknown_table', sprintf('"%s" does not exist or you cannot read it.', $missing));
    }

    /**
     * @return array<string, scalar|null>
     */
    private function context(DataExport $export): array
    {
        return [
            'export_id' => $export->id,
            'connection_id' => $export->connection_profile_id,
            'source' => $export->source_kind->value,
            'format' => $export->format->value,
            'rows' => $export->rows_written,
            'bytes' => $export->bytes_written,
        ];
    }
}
