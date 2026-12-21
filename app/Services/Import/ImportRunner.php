<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\RowImportInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Import\ImportTable;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Schema\TableDefinition;
use App\Data\Import\ImportLimits;
use App\Data\Import\ImportPlan;
use App\Enums\DriverFeature;
use App\Enums\ImportFormat;
use App\Enums\ImportStatus;
use App\Enums\Permission;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Import\ImportFailedException;
use App\Models\ConnectionProfile;
use App\Models\DataImport;
use App\Services\Audit\AuditLogger;
use App\Services\Database\ConnectionConfigFactory;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Database\SchemaManagementService;
use App\Support\Database\ErrorMessageSanitizer;
use Closure;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Support\Facades\Crypt;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The work of one import job: rows into a table in one transaction, or the statements of
 * an SQL file; then how it ended. Never throws for a failed import.
 *
 * The queue only carries the import's id, so everything is loaded and authorized again
 * here: between the request and the job the user may have lost access.
 */
final class ImportRunner
{
    private const MAX_WARNINGS = 100;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param  (Closure(): float)|null  $clock  Seconds; injectable for tests.
     */
    public function __construct(
        private readonly DatabaseConnectionManager $connections,
        private readonly ConnectionConfigFactory $configs,
        private readonly ImportStorage $storage,
        private readonly RowImporter $rows,
        private readonly SqlFileRunner $sql,
        private readonly SchemaManagementService $schema,
        private readonly ImportLimits $limits,
        private readonly Gate $gate,
        private readonly AuditLogger $audit,
        private readonly LoggerInterface $logger,
        private readonly ErrorMessageSanitizer $sanitizer,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    public function run(string $importId): void
    {
        // Only one delivery of the job gets the import.
        $claimed = DataImport::query()->whereKey($importId)->where('status', ImportStatus::Queued)
            ->update(['status' => ImportStatus::Running->value, 'started_at' => now(), 'heartbeat_at' => now()]);
        $import = $claimed > 0 ? DataImport::query()->with(['user', 'connectionProfile'])->find($importId) : null;

        if ($import === null) {
            return;
        }

        $progress = new ImportProgress($import, $this->storage, $this->limits, $this->clock);
        $plan = ImportPlan::fromArray((array) ($import->options['plan'] ?? []));
        $profile = $import->connectionProfile;
        $config = null;
        $created = null;
        $sha256 = null;

        try {
            if ($profile === null || ! $this->allowed($import, $profile, $plan)) {
                throw new ImportFailedException('access_revoked', 'You no longer have access to this connection, or may no longer import into it.');
            }

            $config = $this->configs->fromProfile($profile);
            $driver = $this->connections->connection($config, $profile->type->selectsDatabaseOnConnect() ? $import->target['database'] : null);

            if (! $driver instanceof RowImportInterface || ! $driver->capabilities()->supports(DriverFeature::DataImport)) {
                throw new ImportFailedException('import_unsupported', 'Imports are not supported for this database engine yet.');
            }

            // So that cancelling can interrupt a statement that is slow.
            if ($driver->capabilities()->supports(DriverFeature::QueryCancellation)) {
                $import->forceFill(['session_id' => $driver->sessionId()])->save();
            }

            if ($import->format === ImportFormat::Sql) {
                $sha256 = (string) hash_file('sha256', $this->storage->path($import));
                $this->runSql($import, $driver, $config, $progress);
            } else {
                $table = $this->table($import, $profile, $plan, $driver, $created);
                $this->runRows($import, $plan, $driver, $table, $progress);
            }
        } catch (Throwable $exception) {
            $this->fail($import, $exception, $config, $progress);
        } finally {
            $this->storage->discard($import);
        }

        if ($created !== null && $profile !== null && $config !== null && ($import->status !== ImportStatus::Completed || $import->rows_inserted === 0)) {
            $this->dropCreated($import, $profile, $config, $created);
        }

        $this->audit->record('import.finish', $import->user, [
            'import_id' => $import->id,
            'connection_id' => $import->connection_profile_id,
            'database' => $import->target['database'],
            'schema' => $import->target['schema'],
            'table' => $import->target['table'],
            'format' => $import->format->value,
            'bytes' => $import->file_bytes,
            'status' => $import->status->value,
            'error_code' => $import->error_code,
            'rows_read' => $import->rows_read,
            'rows_inserted' => $import->rows_inserted,
            'rows_updated' => $import->rows_updated,
            'rows_kept' => $import->rows_kept,
            'rows_bad' => $import->rows_bad,
            'statements_run' => $import->statements_run,
            'sha256' => $sha256,
            'duration_ms' => (int) round($progress->seconds() * 1000),
        ]);
    }

    private function allowed(DataImport $import, ConnectionProfile $profile, ImportPlan $plan): bool
    {
        $user = $import->user;
        $gate = $this->gate->forUser($user);
        $needs = $import->format === ImportFormat::Sql
            ? [Permission::ImportData, Permission::ExecuteSql, Permission::ModifySchema]
            : [Permission::ImportData, Permission::ModifyRecords, ...($plan->newTable !== null ? [Permission::ModifySchema] : [])];

        foreach ($needs as $permission) {
            if (! $gate->allows($permission->value, $profile)) {
                return false;
            }
        }

        return $user->is_active && $gate->allows('use', $profile);
    }

    /**
     * The table to write to, created first when the plan asks for a new one.
     *
     * @param-out TableReference|null  $created
     *
     * @throws ImportFailedException|DatabaseDriverException
     */
    private function table(DataImport $import, ConnectionProfile $profile, ImportPlan $plan, DatabaseDriverInterface&RowImportInterface $driver, ?TableReference &$created): ImportTable
    {
        $target = $import->target;
        $schema = $profile->type->supportsSchemas() ? $target['schema'] : null;

        if ($plan->newTable !== null) {
            $name = $plan->newTable['definition']['name'] ?? null;

            if (! is_string($name) || trim($name) === '') {
                throw new ImportFailedException('invalid_plan', 'The new table has no name.');
            }

            $place = new TableReference($name, $schema, $target['database']);
            $definition = TableDefinition::fromArray($plan->newTable['definition'], $place);
            $result = $this->schema->createForImport($import->user, $profile, $driver, $place, $definition, $plan->newTable['planHash']);
            $reference = new TableReference($definition->table->name, $schema, $target['database']);

            if (! $result->succeeded) {
                throw new ImportFailedException('table_not_created', 'The new table could not be created: '.($result->message ?? 'the server refused it.'));
            }

            $created = $reference;
            $import->forceFill(['target' => ['database' => $target['database'], 'schema' => $schema, 'table' => $reference->name]])->save();

            return $driver->importTable($reference)
                ?? throw new ImportFailedException('table_not_found', sprintf('The new table “%s” was not found after it was created.', $reference->name));
        }

        $table = $driver->importTable(new TableReference((string) $target['table'], $schema, $target['database']))
            ?? throw new ImportFailedException('table_not_found', sprintf('The table “%s” no longer exists.', (string) $target['table']));

        if ($plan->tableVersion === null || ! hash_equals($table->version(), $plan->tableVersion)) {
            throw new ImportFailedException('table_changed', 'The table was changed since you chose its columns. Start the import again.');
        }

        return $table;
    }

    /**
     * @throws ImportFailedException|ImportStopped|DatabaseDriverException
     */
    private function runRows(DataImport $import, ImportPlan $plan, DatabaseDriverInterface&RowImportInterface $driver, ImportTable $table, ImportProgress $progress): void
    {
        $fields = array_values(array_filter(array_map(
            static fn (mixed $field): ?string => is_array($field) && isset($field['name']) ? (string) $field['name'] : null,
            (array) ($import->inspection['fields'] ?? []),
        ), static fn (?string $name): bool => $name !== null));

        $outcome = $this->rows->import($import, $plan, $driver, $table, $fields, $progress, $this->limits->timeoutSeconds);
        $progress->save();
        $import->forceFill([
            'bad_rows' => $outcome->badRows,
            'warnings' => array_slice($outcome->warnings, 0, self::MAX_WARNINGS),
            'rejected_path' => $outcome->rejected ? basename($this->storage->rejectedPath($import)) : null,
            'expires_at' => $outcome->rejected ? now()->addHours($this->limits->retentionHours) : null,
        ])->save();

        if ($outcome->errorCode !== null) {
            $import->finish(ImportStatus::Failed, $outcome->errorCode, (string) $outcome->message, from: ImportStatus::Running);

            return;
        }

        $import->finish(ImportStatus::Completed, from: ImportStatus::Running);
    }

    /**
     * @throws ImportFailedException|ImportStopped|DatabaseDriverException
     */
    private function runSql(DataImport $import, DatabaseDriverInterface $driver, ConnectionConfig $config, ImportProgress $progress): void
    {
        try {
            $warnings = $this->sql->run($driver, $this->storage->path($import), $progress, $config);
        } finally {
            // The script may have changed the session (SET, USE…): nothing reuses it.
            $this->connections->disconnect($config->id);
        }

        $progress->save();
        $import->forceFill(['warnings' => $warnings])->save();
        $import->finish(ImportStatus::Completed, from: ImportStatus::Running);
    }

    private function fail(DataImport $import, Throwable $exception, ?ConnectionConfig $config, ImportProgress $progress): void
    {
        $progress->undo();
        $progress->save();
        $import->refresh();

        // Cancelling interrupts the statement, which then looks like a failure.
        if ($import->cancel_requested) {
            $import->finish(ImportStatus::Cancelled);

            return;
        }

        if ($exception instanceof ImportStopped) {
            return; // ended by someone else: their status stands
        }

        $staying = $progress->staying('it');
        $then = $staying === null ? '' : ' '.$staying;

        if ($exception instanceof ImportFailedException) {
            $import->finish(ImportStatus::Failed, $exception->errorCode, $this->sanitizer->sanitize($exception->getMessage(), $config).$then);
        } elseif ($exception instanceof DatabaseDriverException) {
            $import->finish(ImportStatus::Failed, $exception->errorCode(), $this->sanitizer->sanitize($exception->getMessage(), $config).$then);
        } else {
            $this->logger->error('An import failed unexpectedly.', ['import' => $import->id, 'exception' => $exception::class, 'at' => basename($exception->getFile()).':'.$exception->getLine()]);
            $import->finish(ImportStatus::Failed, 'unexpected_error', 'The import failed unexpectedly.'.$then);
        }
    }

    /**
     * Remove a table the import created and nothing was written to.
     */
    private function dropCreated(DataImport $import, ConnectionProfile $profile, ConnectionConfig $config, TableReference $table): void
    {
        try {
            $driver = $this->connections->connection($config, $profile->type->selectsDatabaseOnConnect() ? $table->database : null);
            $dropped = $this->schema->dropEmptyForImport($import->user, $profile, $driver, $table);
        } catch (Throwable $exception) {
            $this->logger->warning('A table an import created could not be removed.', ['import' => $import->id, 'exception' => $exception::class]);
            $dropped = false;
        }

        if ($dropped && $import->error_message !== null) {
            DataImport::query()->whereKey($import->id)->update([
                'error_message' => Crypt::encryptString($import->error_message.sprintf(' The new table “%s” was removed.', $table->name)),
            ]);
            $import->refresh();
        }
    }
}
