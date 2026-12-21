<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\RowExportInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Export\ExportRowStream;
use App\Data\Database\Export\TableStructure;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Export\ExportLimits;
use App\Data\Export\ExportSource;
use App\Enums\DriverFeature;
use App\Enums\ExportFormat;
use App\Enums\ExportSourceKind;
use App\Enums\ExportStatus;
use App\Enums\Permission;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Export\ExportFailedException;
use App\Models\ConnectionProfile;
use App\Models\DataExport;
use App\Services\Audit\AuditLogger;
use App\Services\Database\ConnectionConfigFactory;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Export\Writers\RowWriter;
use App\Support\Database\ErrorMessageSanitizer;
use Closure;
use Illuminate\Contracts\Auth\Access\Gate;
use Psr\Log\LoggerInterface;
use Throwable;
use ZipArchive;

/**
 * The work of one export job: read everything in one read-only snapshot, write the file,
 * and record how it ended. Never throws for a failed export.
 *
 * The queue only carries the export's id, so everything is loaded and authorized again
 * here: between the request and the job the user may have lost access.
 */
final class ExportRunner
{
    private const MAX_WARNINGS = 100;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @var list<string> */
    private array $warnings = [];

    /**
     * @param  (Closure(): float)|null  $clock  Seconds; injectable for tests.
     */
    public function __construct(
        private readonly DatabaseConnectionManager $connections,
        private readonly ConnectionConfigFactory $configs,
        private readonly ExportStorage $storage,
        private readonly ExportWriterFactory $writers,
        private readonly ExportLimits $limits,
        private readonly Gate $gate,
        private readonly AuditLogger $audit,
        private readonly LoggerInterface $logger,
        private readonly ErrorMessageSanitizer $sanitizer,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    public function run(string $exportId): void
    {
        // Only one delivery of the job gets the export.
        $claimed = DataExport::query()->whereKey($exportId)->where('status', ExportStatus::Queued)
            ->update(['status' => ExportStatus::Running->value, 'started_at' => now(), 'heartbeat_at' => now()]);
        $export = $claimed > 0 ? DataExport::query()->with(['user', 'connectionProfile'])->find($exportId) : null;

        if ($export === null) {
            return;
        }

        $this->warnings = [];
        $progress = new ExportProgress($export, $this->storage, $this->limits, $this->clock);
        $profile = $export->connectionProfile;
        $config = null;

        try {
            if ($profile === null || ! $this->allowed($export, $profile)) {
                throw new ExportFailedException('access_revoked', 'You no longer have access to this connection, or may no longer export its data.');
            }

            $config = $this->configs->fromProfile($profile);
            $this->write($export, $profile, $config, $progress);
            $bytes = (int) filesize($this->storage->path($export).'.part');
            $progress->check();
            $progress->save($bytes);
            $this->storage->commit($export);

            if (! $export->finish(ExportStatus::Completed, warnings: $this->warnings, expiresAt: now()->addHours($this->limits->retentionHours), from: ExportStatus::Running)) {
                $this->storage->discard($export);
            }
        } catch (Throwable $exception) {
            $this->storage->discard($export);
            $this->fail($export, $exception, $config);
        }

        $this->audit->record('export.finish', $export->user, [
            'export_id' => $export->id,
            'connection_id' => $export->connection_profile_id,
            'source' => $export->source_kind->value,
            'format' => $export->format->value,
            'status' => $export->status->value,
            'error_code' => $export->error_code,
            'rows' => $export->rows_written,
            'bytes' => $export->bytes_written,
            'duration_ms' => (int) round($progress->seconds() * 1000),
        ]);
    }

    private function allowed(DataExport $export, ConnectionProfile $profile): bool
    {
        $user = $export->user;
        $gate = $this->gate->forUser($user);

        return $user->is_active
            && $gate->allows('use', $profile)
            && $gate->allows(Permission::ExportData->value, $profile)
            && ($export->source_kind !== ExportSourceKind::Query || $gate->allows(Permission::ExecuteSql->value, $profile));
    }

    private function fail(DataExport $export, Throwable $exception, ?ConnectionConfig $config): void
    {
        $export->refresh();

        // Cancelling interrupts the statement, which then looks like a failure.
        if ($export->cancel_requested) {
            $export->finish(ExportStatus::Cancelled);

            return;
        }

        if ($exception instanceof ExportStopped) {
            return; // ended by someone else: their status stands
        }

        if ($exception instanceof ExportFailedException) {
            $export->finish(ExportStatus::Failed, $exception->errorCode, $this->sanitizer->sanitize($exception->getMessage(), $config));
        } elseif ($exception instanceof DatabaseDriverException) {
            $export->finish(ExportStatus::Failed, $exception->errorCode(), $this->sanitizer->sanitize($exception->getMessage(), $config));
        } else {
            $this->logger->error('An export failed unexpectedly.', ['export' => $export->id, 'exception' => $exception::class, 'at' => basename($exception->getFile()).':'.$exception->getLine()]);
            $export->finish(ExportStatus::Failed, 'unexpected_error', 'The export failed unexpectedly.');
        }
    }

    /**
     * @throws ExportFailedException|ExportStopped|DatabaseDriverException
     */
    private function write(DataExport $export, ConnectionProfile $profile, ConnectionConfig $config, ExportProgress $progress): void
    {
        $source = ExportSource::fromArray($export->source_kind, $export->source ?? []);
        $path = $this->storage->begin($export);
        $driver = $this->connections->connection($config, $profile->type->selectsDatabaseOnConnect() ? $source->database : null);

        if (! $driver instanceof RowExportInterface || ! $driver->capabilities()->supports(DriverFeature::DataExport)) {
            throw new ExportFailedException('export_unsupported', 'Exports are not supported for this database engine yet.');
        }

        // So that cancelling can interrupt a statement that gives no rows yet.
        if ($driver->capabilities()->supports(DriverFeature::QueryCancellation)) {
            $export->forceFill(['session_id' => $driver->sessionId()])->save();
        }

        try {
            $driver->beginExport($this->limits->timeoutSeconds);
            $this->warn($driver->exportWarnings());
            $progress->check();

            match (true) {
                $export->format === ExportFormat::Sql => $this->writeSql($export, $source, $driver, $path, $progress),
                $export->isZip() => $this->writeZip($export, $source, $driver, $path, $progress),
                default => $this->writeFile($export, $driver, $path, $progress, $source->kind === ExportSourceKind::Query ? $export->name : $source->tables[0]->name, fn (): ExportRowStream => $source->kind === ExportSourceKind::Query
                    ? $driver->streamQuery((string) $source->sql)
                    : $driver->streamTable($source->tables[0], $source->request, $source->keys)),
            };
        } finally {
            $driver->endExport();
        }
    }

    /**
     * @param  Closure(): ExportRowStream  $open
     *
     * @throws ExportFailedException|ExportStopped|DatabaseDriverException
     */
    private function writeFile(DataExport $export, DatabaseDriverInterface&RowExportInterface $driver, string $path, ExportProgress $progress, string $name, Closure $open): void
    {
        $writer = $this->writers->make($export->format, $export->options ?? [], $driver, $this->storage->tempDirectory($export));
        $this->withWriter($writer, $path, $progress, function () use ($writer, $progress, $name, $open): void {
            $this->copyRows($writer, $name, $open(), $progress);
            $progress->tableDone();
        });
        $this->warn($writer->warnings());
    }

    /**
     * @throws ExportFailedException|ExportStopped|DatabaseDriverException
     */
    private function writeZip(DataExport $export, ExportSource $source, DatabaseDriverInterface&RowExportInterface $driver, string $path, ExportProgress $progress): void
    {
        $this->writers->requireZip();
        $directory = $this->storage->tempDirectory($export);
        $names = FileNames::unique(array_map(static fn (TableReference $table): string => $table->name, $source->tables));
        $entries = [];

        foreach ($source->tables as $index => $table) {
            $file = $directory.DIRECTORY_SEPARATOR.$index.'.'.$export->format->extension();
            $before = count($this->warnings);
            $this->writeFile($export, $driver, $file, $progress, $table->name, static fn (): ExportRowStream => $driver->streamTable($table, new TableDataRequest));
            $this->warnings = [...array_slice($this->warnings, 0, $before), ...array_map(static fn (string $line): string => $table->name.': '.$line, array_slice($this->warnings, $before))];
            $entries[$file] = $names[$index].'.'.$export->format->extension();
        }

        $this->storage->assertRoom($progress->bytes());
        $zip = new ZipArchive;
        $written = $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true;

        foreach ($entries as $file => $entry) {
            $written = $written && $zip->addFile($file, $entry, 0, 0, ZipArchive::FL_ENC_UTF_8);
        }

        if (! $written || ! @$zip->close()) {
            throw new ExportFailedException('disk_write_failed', 'The ZIP file could not be written. The server may be out of disk space.');
        }
    }

    /**
     * @throws ExportFailedException|ExportStopped|DatabaseDriverException
     */
    private function writeSql(DataExport $export, ExportSource $source, DatabaseDriverInterface&RowExportInterface $driver, string $path, ExportProgress $progress): void
    {
        $options = $export->options ?? [];
        $writer = $this->writers->sql($driver);
        $script = new SqlScript($driver, $writer, $this->writers->sqlOptions($options));

        $this->withWriter($writer, $path, $progress, function () use ($export, $source, $driver, $options, $writer, $script, $progress): void {
            if ($source->kind === ExportSourceKind::Query) {
                $script->query((string) ($options['targetTable'] ?? $export->name), function () use ($source, $driver, $writer, $progress): void {
                    $this->copyRows($writer, '', $driver->streamQuery((string) $source->sql), $progress);
                    $progress->tableDone();
                });

                return;
            }

            $this->warn($script->tables($source->tables, function (TableReference $table, TableStructure $structure) use ($source, $driver, $writer, $progress): void {
                $chosen = $source->request->columns;
                $columns = $chosen === null ? $structure->insertColumns : array_values(array_intersect($chosen, $structure->insertColumns));

                if ($columns !== []) {
                    $request = new TableDataRequest(orderBy: $source->request->orderBy, columns: $columns, filter: $source->request->filter, search: $source->request->search);
                    $this->copyRows($writer, $table->name, $driver->streamTable($table, $request, $source->keys), $progress);
                }

                $progress->tableDone();
            }));
        });
        $this->warn($writer->warnings());
    }

    /**
     * @param  Closure(): void  $write
     *
     * @throws ExportFailedException|ExportStopped|DatabaseDriverException
     */
    private function withWriter(RowWriter $writer, string $path, ExportProgress $progress, Closure $write): void
    {
        try {
            $writer->open($path);
            $progress->startFile($writer);
            $write();
            $writer->close();
            $progress->endFile();
        } catch (Throwable $exception) {
            $writer->abort(); // Windows cannot delete a file that is still open

            throw $exception;
        }
    }

    /**
     * @throws ExportFailedException|ExportStopped|DatabaseDriverException
     */
    private function copyRows(RowWriter $writer, string $name, ExportRowStream $stream, ExportProgress $progress): void
    {
        $writer->startTable($name, $stream->columns);

        foreach ($stream->rows as $row) {
            $writer->row($row);
            $progress->row();
        }

        $writer->endTable();
    }

    /**
     * @param  list<string>  $warnings
     */
    private function warn(array $warnings): void
    {
        foreach ($warnings as $warning) {
            if (count($this->warnings) === self::MAX_WARNINGS) {
                $this->warnings[] = 'There are more warnings like these.';
            }

            if (count($this->warnings) < self::MAX_WARNINGS) {
                $this->warnings[] = $warning;
            }
        }
    }
}
