<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\RowImportInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Export\RawBytes;
use App\Data\Database\Import\ImportColumn;
use App\Data\Database\Import\ImportTable;
use App\Data\Database\Metadata\TableReference;
use App\Data\Import\DetectedField;
use App\Data\Import\ImportRecord;
use App\Enums\DriverFeature;
use App\Enums\ImportFormat;
use App\Enums\ImportStatus;
use App\Enums\Permission;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Import\ImportFailedException;
use App\Models\ConnectionProfile;
use App\Models\DataImport;
use App\Services\Database\ConnectionConfigFactory;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Import\Readers\XlsxReader;
use App\Support\Database\ErrorMessageSanitizer;
use App\Support\Sql\SqlDialect;
use App\Support\Sql\SqlFileReader;
use App\Support\Sql\SqlSecretRedactor;
use Illuminate\Contracts\Auth\Access\Gate;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads the start of an uploaded file for the wizard: its fields and their types, the
 * first rows, the bad rows among them, and the table they would go into. A file that does
 * not read with the chosen options gets an error, and the import stays ready for others.
 */
final readonly class ImportInspector
{
    /** Records the types are guessed from. */
    public const SAMPLE_RECORDS = 1000;

    public const PREVIEW_ROWS = 50;

    public const PREVIEW_STATEMENTS = 20;

    /** Characters of a value, or of a statement, in the preview. */
    private const PREVIEW_CHARACTERS = 1000;

    public function __construct(
        private DatabaseConnectionManager $connections,
        private ConnectionConfigFactory $configs,
        private ImportStorage $storage,
        private ReaderFactory $readers,
        private Gate $gate,
        private LoggerInterface $logger,
        private ErrorMessageSanitizer $sanitizer,
    ) {}

    public function inspect(string $importId): void
    {
        // Only one delivery of the job gets it; a request to inspect again clears the heartbeat.
        $claimed = DataImport::query()->whereKey($importId)->where('status', ImportStatus::Inspecting)->whereNull('heartbeat_at')
            ->update(['heartbeat_at' => now()]);
        $import = $claimed > 0 ? DataImport::query()->with(['user', 'connectionProfile'])->find($importId) : null;

        if ($import === null) {
            return;
        }

        if ($import->cancel_requested) {
            $this->end($import, ImportStatus::Cancelled);

            return;
        }

        $profile = $import->connectionProfile;

        if ($profile === null || ! $this->allowed($import, $profile)) {
            $this->end($import, ImportStatus::Failed, 'access_revoked', 'You no longer have access to this connection, or may no longer import into it.');

            return;
        }

        $config = null;

        try {
            $config = $this->configs->fromProfile($profile);
            $inspection = $import->format === ImportFormat::Sql
                ? $this->statements($import, $profile)
                : $this->records($import, $profile, $config);
        } catch (ImportFailedException $exception) {
            $inspection = self::failed($exception->errorCode, $this->sanitizer->sanitize($exception->getMessage(), $config));
        } catch (DatabaseDriverException $exception) {
            $inspection = self::failed($exception->errorCode(), $this->sanitizer->sanitize($exception->getMessage(), $config));
        } catch (Throwable $exception) {
            $this->logger->error('An import could not be inspected.', ['import' => $import->id, 'exception' => $exception::class, 'at' => basename($exception->getFile()).':'.$exception->getLine()]);
            $inspection = self::failed('unexpected_error', 'The file could not be read.');
        } finally {
            $this->storage->discardTemporary($import);
        }

        // The cast encrypts it; the update stays guarded by the status.
        $import->inspection = $inspection;
        $ready = DataImport::query()->whereKey($import->id)->where('status', ImportStatus::Inspecting)->where('cancel_requested', false)
            ->update(['status' => ImportStatus::Ready->value, 'inspection' => $import->getAttributes()['inspection'], 'heartbeat_at' => null]) > 0;

        if (! $ready && $import->refresh()->cancel_requested) {
            $this->end($import, ImportStatus::Cancelled);
        }
    }

    private function allowed(DataImport $import, ConnectionProfile $profile): bool
    {
        $gate = $this->gate->forUser($import->user);

        return $import->user->is_active && $gate->allows('use', $profile) && $gate->allows(Permission::ImportData->value);
    }

    private function end(DataImport $import, ImportStatus $status, ?string $code = null, ?string $message = null): void
    {
        if ($import->finish($status, $code, $message)) {
            $this->storage->discardAll($import);
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ImportFailedException|DatabaseDriverException
     */
    private function records(DataImport $import, ConnectionProfile $profile, ConnectionConfig $config): array
    {
        $reader = $this->readers->make($import->format, (array) ($import->options['reader'] ?? []), $this->storage->tempDirectory($import));
        $rows = [];
        $badRows = [];

        try {
            $reader->open($this->storage->path($import));
            $detector = new TypeDetector($reader->fields());
            $count = 0;

            foreach ($reader->records() as $record) {
                if ($record->error !== null) {
                    $badRows[] = ['position' => $record->position, 'column' => null, 'reason' => $record->error];
                } else {
                    $detector->add($record);
                    $rows[] = $record;
                }

                if (++$count >= self::SAMPLE_RECORDS) {
                    break;
                }
            }

            $sheets = $reader instanceof XlsxReader ? $reader->sheets() : [];
        } finally {
            $reader->close();
        }

        $fields = $detector->fields();
        $driver = $this->driver($import, $profile, $config);
        $table = $import->target['table'] === null ? null : $driver->importTable(new TableReference(
            $import->target['table'],
            $profile->type->supportsSchemas() ? $import->target['schema'] : null,
            $import->target['database'],
        ));

        if ($import->target['table'] !== null && $table === null) {
            throw new ImportFailedException('table_not_found', sprintf('The table “%s” no longer exists.', $import->target['table']));
        }

        return [
            'fields' => array_map(static fn (DetectedField $field): array => [
                'name' => $field->name,
                'type' => $field->type->value,
                'maxLength' => $field->maxLength,
                'nullable' => $field->nullable,
                'suggestedType' => $table === null ? $driver->importColumnType($field) : null,
            ], $fields),
            'rows' => array_map(static fn (ImportRecord $record): array => array_map(
                static fn (DetectedField $field): ?string => self::shown($record->values[$field->name] ?? null),
                $fields,
            ), array_slice($rows, 0, self::PREVIEW_ROWS)),
            'sheets' => $sheets,
            'table' => $table === null ? null : self::table($table),
            'badRows' => $badRows,
            'error' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ImportFailedException
     */
    private function statements(DataImport $import, ConnectionProfile $profile): array
    {
        $reader = new SqlFileReader($this->storage->path($import), SqlDialect::for($profile->type));
        $statements = [];

        foreach ($reader->statements() as $statement) {
            $statements[] = ['line' => $statement->startLine, 'text' => mb_strimwidth(mb_scrub(SqlSecretRedactor::redact($statement->sql), 'UTF-8'), 0, self::PREVIEW_CHARACTERS, '…', 'UTF-8')];

            if (count($statements) >= self::PREVIEW_STATEMENTS) {
                break;
            }
        }

        return ['fields' => [], 'rows' => [], 'sheets' => [], 'table' => null, 'badRows' => [], 'statements' => $statements, 'error' => null];
    }

    /**
     * @throws ImportFailedException|DatabaseDriverException
     */
    private function driver(DataImport $import, ConnectionProfile $profile, ConnectionConfig $config): DatabaseDriverInterface&RowImportInterface
    {
        $driver = $this->connections->connection($config, $profile->type->selectsDatabaseOnConnect() ? $import->target['database'] : null);

        if (! $driver instanceof RowImportInterface || ! $driver->capabilities()->supports(DriverFeature::DataImport)) {
            throw new ImportFailedException('import_unsupported', 'Imports are not supported for this database engine yet.');
        }

        return $driver;
    }

    /**
     * @return array{columns: list<array<string, mixed>>, keys: list<list<string>>, transactional: bool, version: string}
     */
    private static function table(ImportTable $table): array
    {
        return [
            'columns' => array_map(static fn (ImportColumn $column): array => [
                'name' => $column->name,
                'dataType' => $column->dataType,
                'kind' => $column->kind->value,
                'nullable' => $column->nullable,
                'hasDefault' => $column->hasDefault,
                'generated' => $column->generated,
            ], $table->columns),
            'keys' => $table->keys,
            'transactional' => $table->transactional,
            'version' => $table->version(),
        ];
    }

    private static function shown(string|bool|RawBytes|null $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'true' : 'false',
            $value instanceof RawBytes => '0x'.strtoupper(bin2hex(substr($value->bytes, 0, intdiv(self::PREVIEW_CHARACTERS, 2)))),
            default => mb_strimwidth(mb_scrub($value, 'UTF-8'), 0, self::PREVIEW_CHARACTERS, '…', 'UTF-8'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function failed(string $code, string $message): array
    {
        return ['fields' => [], 'rows' => [], 'sheets' => [], 'table' => null, 'badRows' => [], 'error' => ['code' => $code, 'message' => $message]];
    }
}
