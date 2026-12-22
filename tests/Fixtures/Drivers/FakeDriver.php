<?php

declare(strict_types=1);

namespace Tests\Fixtures\Drivers;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\ObjectEditorInterface;
use App\Contracts\Database\RecordEditorInterface;
use App\Contracts\Database\RowExportInterface;
use App\Contracts\Database\RowImportInterface;
use App\Contracts\Database\SchemaEditorInterface;
use App\Contracts\Database\ServerMonitorInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\ConnectionTestResult;
use App\Data\Database\DriverCapabilities;
use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\ExportRowStream;
use App\Data\Database\Export\RawBytes;
use App\Data\Database\Export\TableStructure;
use App\Data\Database\Import\ImportBatchResult;
use App\Data\Database\Import\ImportTable;
use App\Data\Database\Import\ImportWrite;
use App\Data\Database\Metadata\ColumnInfo;
use App\Data\Database\Metadata\DatabaseInfo;
use App\Data\Database\Metadata\IndexInfo;
use App\Data\Database\Metadata\TableInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Monitor\ServerStatus;
use App\Data\Database\Monitor\SessionList;
use App\Data\Database\Monitor\VariableList;
use App\Data\Database\Objects\ObjectApplyResult;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Objects\RoutineParameter;
use App\Data\Database\Objects\RoutineRunResult;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\QueryResult;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Database\Records\BoundStatement;
use App\Data\Database\Records\DataColumn;
use App\Data\Database\Records\RowChange;
use App\Data\Database\Schema\ReferencingForeignKey;
use App\Data\Database\Schema\SchemaApplyResult;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\SchemaWarning;
use App\Data\Database\Schema\TableDefinition;
use App\Data\Import\DetectedField;
use App\Data\Import\MissingValue;
use App\Enums\DatabaseObjectType;
use App\Enums\DriverFeature;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Enums\TableAction;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\NotConnectedException;
use App\Exceptions\Database\RowRejectedException;
use App\Support\Sql\CreateStatementHead;
use Closure;
use Throwable;

/**
 * In-memory test double for DatabaseConnectionManager tests. Performs no I/O.
 * Behaviour is controlled and observed through static state (reset() in setUp).
 */
abstract class FakeDriver implements DatabaseDriverInterface, ObjectEditorInterface, RecordEditorInterface, RowExportInterface, RowImportInterface, SchemaEditorInterface, ServerMonitorInterface
{
    /** @var list<TableInfo> What getTables() reports (any database and schema). */
    public static array $tables = [];

    /** @var list<ColumnInfo> What getColumns() reports (any table). */
    public static array $columns = [];

    /** @var list<IndexInfo> What getIndexes() reports (any table). */
    public static array $indexes = [];

    /** What getTableData() returns. */
    public static ?QueryResult $tableData = null;

    /** @var list<TableDataRequest> */
    public static array $tableDataRequests = [];

    /** Rows each row change statement reports as affected, unless scripted in $queryResults. */
    public static int $changeAffected = 1;

    /** What countRowsWithKey() reports. */
    public static int $keyCount = 1;

    /** @var list<string> */
    public static array $log = [];

    public static ?Throwable $failConnectWith = null;

    public static bool $pingResult = true;

    public static ?ConnectionConfig $lastConfig = null;

    /** @var array<string, QueryResult|Throwable> Scripted outcomes of executeQuery(), by exact SQL. */
    public static array $queryResults = [];

    /** @var list<array{sql: string, options: QueryOptions|null}> */
    public static array $executed = [];

    /** Simulated server-side transaction, opened by BEGIN and closed by COMMIT/ROLLBACK. */
    public static bool $transactionOpen = false;

    /** @var list<string> */
    public static array $cancelled = [];

    /** @var array<string, string> What columnReadOnlyReason() answers, by data type. */
    public static array $readOnlyReasons = [];

    /** @var array<string, string> What valueProblem() answers, by value. */
    public static array $valueProblems = [];

    /** @var list<array{string, string}> valueProblem() calls: column name and value. */
    public static array $valueChecks = [];

    /** @var list<string> Names getDatabases() reports. */
    public static array $databases = [];

    /** @var array<string, TableDefinition> What readTableDefinition() reports, by table name. */
    public static array $definitions = [];

    /** What planTableChange() returns (default: one "ALTER <table>" statement). */
    public static ?SchemaChangePlan $plan = null;

    /** What applySchemaPlan() returns (default: every statement applied). */
    public static ?SchemaApplyResult $applyResult = null;

    /** @var list<SchemaChangePlan> Plans passed to applySchemaPlan(). */
    public static array $appliedPlans = [];

    /** @var list<ReferencingForeignKey> What referencingForeignKeys() reports. */
    public static array $referencing = [];

    /**
     * When set, applySchemaPlan() replaces the definitions with these (the table as the
     * applied plan left it).
     *
     * @var array<string, TableDefinition>|null
     */
    public static ?array $definitionsAfterApply = null;

    /**
     * Object definitions by "kind:name" (Phase 6B).
     *
     * @var array<string, string>
     */
    public static array $objects = [];

    /** @var list<array{string, mixed}> Object editor calls, in order. */
    public static array $objectCalls = [];

    public static ?ObjectApplyResult $objectApplyResult = null;

    public static ?DatabaseDriverException $objectApplyException = null;

    /** @var list<RoutineParameter> */
    public static array $parameters = [];

    public static ?RoutineRunResult $runResult = null;

    /** @var list<string> */
    public static array $maintenanceMessages = ['done'];

    /**
     * Rows of streamTable() and streamQuery(), by table name or SQL: the rows (one "id"
     * column), a Closure giving them, a whole stream, or what is thrown instead.
     *
     * @var array<string, list<list<mixed>>|Closure|ExportRowStream|Throwable>
     */
    public static array $exportStreams = [];

    /** @var list<array{string, mixed}> Export calls, in order. */
    public static array $exportLog = [];

    /** @var list<string> What exportWarnings() gives. */
    public static array $exportWarnings = [];

    /** @var array<string, ImportTable> Tables an import sees, by name. */
    public static array $importTables = [];

    /** @var array<string, ImportTable>|null Replaces after a schema plan was applied. */
    public static ?array $importTablesAfterApply = null;

    /** @var list<array{string, mixed}> Import calls, in order. */
    public static array $importLog = [];

    /** @var list<list<mixed>> Rows written and committed. */
    public static array $importedRows = [];

    /** @var list<list<mixed>> Rows written, not committed yet. */
    public static array $pendingRows = [];

    /**
     * Decides about each row written: a message rejects it, an exception fails the write.
     *
     * @var (Closure(list<mixed>): (string|Throwable|null))|null
     */
    public static ?Closure $rowCheck = null;

    /** @var (Closure(list<mixed>): string)|null 'inserted', 'updated' or 'kept'; default inserted. */
    public static ?Closure $rowOutcome = null;

    public static int $maxBatchRows = 500;

    public static ?Throwable $commitFailure = null;

    /** @var (Closure(): void)|null Runs when an import commits, before anything else. */
    public static ?Closure $onCommit = null;

    /** Whether the driver reports the server monitor (Phase 9C). */
    public static bool $monitors = true;

    public static ?SessionList $sessions = null;

    public static ?ServerStatus $status = null;

    public static ?VariableList $variables = null;

    /** @var list<string> Session ids given to stopQuery(). */
    public static array $stopped = [];

    /** @var list<string> Session ids given to killSession(). */
    public static array $killed = [];

    /** What stopQuery() and killSession() answer. */
    public static bool $monitorActionResult = true;

    /** Thrown by stopQuery() and killSession(). */
    public static ?DatabaseDriverException $monitorActionFailure = null;

    /** Whether the table of the running import can undo its rows (MyISAM cannot). */
    private static bool $importUndoable = true;

    public static ?Throwable $beginImportFailure = null;

    private bool $connected = false;

    public static function reset(): void
    {
        self::$queryResults = [];
        self::$executed = [];
        self::$transactionOpen = false;
        self::$cancelled = [];
        self::$readOnlyReasons = [];
        self::$valueProblems = [];
        self::$valueChecks = [];
        self::$databases = [];
        self::$log = [];
        self::$failConnectWith = null;
        self::$pingResult = true;
        self::$lastConfig = null;
        self::$tables = [];
        self::$columns = [];
        self::$indexes = [];
        self::$tableData = null;
        self::$tableDataRequests = [];
        self::$changeAffected = 1;
        self::$keyCount = 1;
        self::$definitions = [];
        self::$plan = null;
        self::$applyResult = null;
        self::$appliedPlans = [];
        self::$referencing = [];
        self::$definitionsAfterApply = null;
        self::$objects = [];
        self::$objectCalls = [];
        self::$objectApplyResult = null;
        self::$objectApplyException = null;
        self::$parameters = [];
        self::$runResult = null;
        self::$maintenanceMessages = ['done'];
        self::$exportStreams = [];
        self::$exportLog = [];
        self::$exportWarnings = [];
        self::$importTables = [];
        self::$importTablesAfterApply = null;
        self::$importLog = [];
        self::$importedRows = [];
        self::$pendingRows = [];
        self::$rowCheck = null;
        self::$rowOutcome = null;
        self::$maxBatchRows = 500;
        self::$commitFailure = null;
        self::$onCommit = null;
        self::$importUndoable = true;
        self::$beginImportFailure = null;
        self::$monitors = true;
        self::$sessions = null;
        self::$status = null;
        self::$variables = null;
        self::$stopped = [];
        self::$killed = [];
        self::$monitorActionResult = true;
        self::$monitorActionFailure = null;
    }

    public function serverSessions(): SessionList
    {
        $this->ensureConnected();

        return self::$sessions ?? new SessionList([]);
    }

    public function serverStatus(): ServerStatus
    {
        $this->ensureConnected();

        return self::$status ?? new ServerStatus(null, null, null, null, null, 'queries/s');
    }

    public function serverVariables(): VariableList
    {
        $this->ensureConnected();

        return self::$variables ?? new VariableList([]);
    }

    public function stopQueryUnavailable(): ?string
    {
        return null;
    }

    public function stopQuery(string $sessionId): bool
    {
        $this->ensureConnected();
        self::$stopped[] = $sessionId;

        return self::$monitorActionFailure === null ? self::$monitorActionResult : throw self::$monitorActionFailure;
    }

    public function killSession(string $sessionId): bool
    {
        $this->ensureConnected();
        self::$killed[] = $sessionId;

        return self::$monitorActionFailure === null ? self::$monitorActionResult : throw self::$monitorActionFailure;
    }

    public static function objectKey(ObjectReference $object): string
    {
        return $object->kind->value.':'.$object->name;
    }

    public function capabilities(): DriverCapabilities
    {
        return new DriverCapabilities([DriverFeature::Transactions, DriverFeature::RecordEditing, DriverFeature::SchemaEditing, DriverFeature::ObjectEditing, DriverFeature::DataExport, DriverFeature::DataImport, ...(self::$monitors ? [DriverFeature::ServerMonitoring] : [])]);
    }

    public function connect(ConnectionConfig $config): void
    {
        self::$log[] = 'connect:'.($config->database ?? '');
        self::$lastConfig = $config;

        if (self::$failConnectWith !== null) {
            throw self::$failConnectWith;
        }

        $this->connected = true;
    }

    public function disconnect(): void
    {
        if ($this->connected) {
            self::$log[] = 'disconnect';
        }

        $this->connected = false;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function ping(): bool
    {
        self::$log[] = 'ping';

        return $this->connected && self::$pingResult;
    }

    public function testConnection(): ConnectionTestResult
    {
        $this->ensureConnected();

        return ConnectionTestResult::succeeded('fake-1.0');
    }

    public function serverVersion(): ?string
    {
        $this->ensureConnected();

        return 'fake-1.0';
    }

    public function getDatabases(): array
    {
        return array_map(static fn (string $name): DatabaseInfo => new DatabaseInfo($name), self::$databases);
    }

    public function getSchemas(string $database): array
    {
        return [];
    }

    public function getTables(string $database, ?string $schema = null): array
    {
        return self::$tables;
    }

    public function getColumns(TableReference $table): array
    {
        return self::$columns;
    }

    public function getIndexes(TableReference $table): array
    {
        return self::$indexes;
    }

    public function getForeignKeys(TableReference $table): array
    {
        return [];
    }

    public function getRoutines(string $database, ?string $schema = null): array
    {
        return [];
    }

    public function getTriggers(string $database, ?string $schema = null): array
    {
        return [];
    }

    public function getRoutineDefinition(string $database, ?string $schema, DatabaseObjectType $kind, string $specificName): ?string
    {
        return null;
    }

    public function getTriggerDefinition(string $database, ?string $schema, string $table, string $name): ?string
    {
        return null;
    }

    public function executeQuery(string $sql, array $bindings = [], ?QueryOptions $options = null): QueryResult
    {
        $this->ensureConnected();
        self::$executed[] = ['sql' => $sql, 'options' => $options];

        $keyword = strtoupper(strtok(ltrim($sql), " \n;") ?: '');

        if ($keyword === 'BEGIN' && ($options === null || ! $options->readOnly)) {
            self::$transactionOpen = true;
        } elseif ($keyword === 'COMMIT' || $keyword === 'ROLLBACK') {
            self::$transactionOpen = false;
        }

        $outcome = self::$queryResults[$sql] ?? QueryResult::affected($keyword === 'CHANGE' ? self::$changeAffected : 0, 0.0);

        if ($outcome instanceof Throwable) {
            throw $outcome;
        }

        return $outcome;
    }

    public function inTransaction(): bool
    {
        $this->ensureConnected();

        return self::$transactionOpen;
    }

    public function rollBackTransaction(): void
    {
        self::$log[] = 'rollback';
        self::$transactionOpen = false;
    }

    public function sessionId(): ?string
    {
        $this->ensureConnected();

        return '4242';
    }

    public function cancelSession(string $sessionId): bool
    {
        $this->ensureConnected();
        self::$cancelled[] = $sessionId;

        return true;
    }

    public function getTableData(TableReference $table, TableDataRequest $request, ?QueryOptions $options = null): QueryResult
    {
        $this->ensureConnected();
        self::$tableDataRequests[] = $request;

        return self::$tableData ?? new QueryResult([], [], 0.0);
    }

    /**
     * "CHANGE <type> <table> <key and values as JSON>": recorded in $executed when run.
     */
    public function rowChangeStatement(TableReference $table, RowChange $change): BoundStatement
    {
        return new BoundStatement(sprintf('CHANGE %s %s %s', $change->type->value, $table->name, json_encode([$change->key, $change->values])), []);
    }

    public function rowChangePreview(TableReference $table, RowChange $change): string
    {
        return 'PREVIEW '.$this->rowChangeStatement($table, $change)->sql;
    }

    public function columnReadOnlyReason(string $dataType, bool $autoIncrement): ?string
    {
        return self::$readOnlyReasons[$dataType] ?? null;
    }

    public function valueProblem(DataColumn $column, string $value): ?string
    {
        self::$valueChecks[] = [$column->name, $value];

        return self::$valueProblems[$value] ?? null;
    }

    public function countRowsWithKey(TableReference $table, array $key, QueryOptions $options): int
    {
        self::$log[] = 'count-key';

        return self::$keyCount;
    }

    public function beginTransaction(): void
    {
        $this->ensureConnected();
        self::$log[] = 'begin';
        self::$transactionOpen = true;
    }

    public function commitTransaction(): void
    {
        $this->ensureConnected();
        self::$log[] = 'commit';
        self::$transactionOpen = false;
    }

    public function readTableDefinition(TableReference $table): ?TableDefinition
    {
        $this->ensureConnected();
        self::$log[] = 'read-definition:'.$table->name;

        return self::$definitions[$table->name] ?? null;
    }

    public function planTableChange(?TableDefinition $current, TableDefinition $desired): SchemaChangePlan
    {
        $this->ensureConnected();

        return self::$plan ?? new SchemaChangePlan(['ALTER '.$desired->table->name], [], true);
    }

    public function applySchemaPlan(SchemaChangePlan $plan, QueryOptions $options): SchemaApplyResult
    {
        $this->ensureConnected();
        self::$appliedPlans[] = $plan;

        if (self::$definitionsAfterApply !== null && (self::$applyResult === null || self::$applyResult->succeeded)) {
            self::$definitions = self::$definitionsAfterApply;
        }

        if (self::$importTablesAfterApply !== null && (self::$applyResult === null || self::$applyResult->succeeded)) {
            self::$importTables = self::$importTablesAfterApply;
        }

        return self::$applyResult ?? new SchemaApplyResult(true, $plan->statements, timeMs: 1.0);
    }

    public function planTableAction(TableReference $table, TableAction $action, ?string $newName, bool $cascade): SchemaChangePlan
    {
        $this->ensureConnected();
        $statement = strtoupper($action->value).' '.$table->name.($newName !== null ? ' TO '.$newName : '').($cascade ? ' CASCADE' : '');
        $warnings = $action === TableAction::Rename ? [] : [new SchemaWarning($action->value, 'Data will be lost.', true)];

        return new SchemaChangePlan([$statement], $warnings, true);
    }

    public function referencingForeignKeys(TableReference $table): array
    {
        $this->ensureConnected();

        return self::$referencing;
    }

    public function schemaEditorInfo(): array
    {
        return [
            'types' => ['int', 'varchar'],
            'defaultExpressions' => ['CURRENT_TIMESTAMP'],
            'referentialActions' => ['NO ACTION', 'CASCADE'],
            'indexMethods' => [],
            'supportsColumnOrder' => true,
            'supportsAutoIncrement' => true,
            'tableOptions' => ['comment'],
        ];
    }

    public function readObjectDefinition(ObjectReference $object): ?string
    {
        $this->ensureConnected();
        self::$objectCalls[] = ['read', $object];

        return self::$objects[self::objectKey($object)] ?? null;
    }

    public function objectExists(ObjectReference $object): bool
    {
        $this->ensureConnected();

        return isset(self::$objects[self::objectKey($object)]);
    }

    public function planObjectSave(?ObjectReference $existing, ?string $currentDefinition, ObjectReference $target, CreateStatementHead $head): ObjectSavePlan
    {
        $this->ensureConnected();
        self::$objectCalls[] = ['plan', $head->statement];
        $statements = $existing === null || $existing->name !== $target->name ? [$head->statement] : ['DROP '.$existing->name, $head->statement];

        return new ObjectSavePlan($statements, [], true, $existing === null ? 'create' : ($existing->name !== $target->name ? 'copy' : 'drop_create'));
    }

    public function applyObjectPlan(ObjectSavePlan $plan, ObjectReference $target, QueryOptions $options): ObjectApplyResult
    {
        $this->ensureConnected();
        self::$objectCalls[] = ['apply', $plan];

        if (self::$objectApplyException !== null) {
            throw self::$objectApplyException;
        }

        $result = self::$objectApplyResult ?? new ObjectApplyResult(true, $plan->statements, timeMs: 1.0);

        if ($result->succeeded) {
            self::$objects[self::objectKey($target)] = (string) ($plan->statements[count($plan->statements) - 1] ?? '');
        }

        return $result;
    }

    public function planObjectAction(ObjectReference $object, ObjectAction $action, ?string $newName): SchemaChangePlan
    {
        $this->ensureConnected();
        $warnings = $action === ObjectAction::Drop ? [new SchemaWarning('drop_object', 'The object will be dropped.', true)] : [];

        return new SchemaChangePlan([strtoupper($action->value).' '.$object->name.($newName !== null ? ' TO '.$newName : '')], $warnings, true);
    }

    public function planMaintenance(TableReference $table, MaintenanceAction $action): SchemaChangePlan
    {
        $this->ensureConnected();

        return new SchemaChangePlan([strtoupper($action->value).' '.$table->name], [], false);
    }

    public function runMaintenance(SchemaChangePlan $plan, QueryOptions $options): array
    {
        $this->ensureConnected();
        self::$objectCalls[] = ['maintenance', $plan];

        return self::$maintenanceMessages;
    }

    public function routineParameters(ObjectReference $routine): array
    {
        $this->ensureConnected();

        return self::$parameters;
    }

    public function runRoutine(ObjectReference $routine, array $arguments, QueryOptions $options, int $maxResultSets, int $maxRows): RoutineRunResult
    {
        $this->ensureConnected();
        self::$objectCalls[] = ['run', $arguments];

        return self::$runResult ?? new RoutineRunResult([], [], 1.0, 'CALL '.$routine->name.'('.implode(', ', array_fill(0, count($arguments), '?')).')');
    }

    public function objectEditorInfo(): array
    {
        return ['kinds' => ['view', 'procedure', 'function', 'trigger'], 'rename' => ['view'], 'triggerToggle' => false, 'maintenance' => ['analyze'], 'definerClause' => false];
    }

    public function beginExport(int $timeoutSeconds): void
    {
        $this->ensureConnected();
        self::$exportLog[] = ['begin', $timeoutSeconds];
    }

    public function endExport(): void
    {
        self::$exportLog[] = ['end', null];
    }

    public function exportWarnings(): array
    {
        return self::$exportWarnings;
    }

    public function streamTable(TableReference $table, TableDataRequest $request, array $keys = []): ExportRowStream
    {
        self::$exportLog[] = ['table', [$table, $request, $keys]];

        return $this->exportStream($table->name);
    }

    public function streamQuery(string $sql): ExportRowStream
    {
        self::$exportLog[] = ['query', $sql];

        return $this->exportStream($sql);
    }

    public function exportLiteral(bool|int|float|string|RawBytes|null $value, ExportColumn $column): string
    {
        return is_string($value) ? "'".$value."'" : (string) json_encode($value);
    }

    public function tableStructure(TableReference $table): TableStructure
    {
        return new TableStructure($this->quoteIdentifier($table->name), ['id'], create: ['CREATE TABLE '.$table->name], omitted: ['A trigger is missing.']);
    }

    public function exportScriptFrame(bool $forQuery = false): array
    {
        return ['header' => ['SET header'], 'footer' => ['SET footer']];
    }

    public function importTable(TableReference $table): ?ImportTable
    {
        $this->ensureConnected();
        self::$importLog[] = ['table', $table->name];

        return self::$importTables[$table->name] ?? null;
    }

    public function importColumnType(DetectedField $field): string
    {
        return 'fake_'.$field->type->value;
    }

    public function beginImport(ImportWrite $write): void
    {
        $this->ensureConnected();
        self::$importLog[] = ['begin', $write];
        self::$importUndoable = $write->table->transactional;

        if (self::$beginImportFailure !== null) {
            throw self::$beginImportFailure;
        }

        self::$pendingRows = [];
    }

    public function insertRows(array $rows): ImportBatchResult
    {
        $this->ensureConnected();
        self::$importLog[] = ['insert', count($rows)];
        $counts = ['inserted' => 0, 'updated' => 0, 'kept' => 0];

        foreach ($rows as $row) {
            $row = array_map(static fn (mixed $value): mixed => $value instanceof MissingValue ? 'DEFAULT' : ($value instanceof RawBytes ? '0x'.bin2hex($value->bytes) : $value), $row);
            $check = self::$rowCheck === null ? null : (self::$rowCheck)($row);

            if ($check instanceof Throwable) {
                throw $check;
            }

            if ($check !== null) {
                throw new RowRejectedException($check);
            }

            $counts[self::$rowOutcome === null ? 'inserted' : (self::$rowOutcome)($row)]++;
        }

        foreach ($rows as $row) {
            self::$pendingRows[] = array_map(static fn (mixed $value): mixed => $value instanceof MissingValue ? 'DEFAULT' : ($value instanceof RawBytes ? '0x'.bin2hex($value->bytes) : $value), $row);
        }

        return new ImportBatchResult($counts['inserted'], $counts['updated'], $counts['kept']);
    }

    public function maxBatchRows(): int
    {
        return self::$maxBatchRows;
    }

    public function commitImport(): void
    {
        self::$importLog[] = ['commit', null];

        if (self::$onCommit !== null) {
            (self::$onCommit)();
        }

        if (self::$commitFailure !== null) {
            self::$pendingRows = [];

            throw self::$commitFailure;
        }

        array_push(self::$importedRows, ...self::$pendingRows);
        self::$pendingRows = [];
    }

    public function rollBackImport(): void
    {
        self::$importLog[] = ['rollback', null];

        if (! self::$importUndoable) {
            array_push(self::$importedRows, ...self::$pendingRows); // written for good
        }

        self::$pendingRows = [];
    }

    public function endImport(): void
    {
        self::$importLog[] = ['end', null];

        if (! self::$importUndoable) {
            array_push(self::$importedRows, ...self::$pendingRows);
        }

        self::$pendingRows = [];
    }

    private function exportStream(string $name): ExportRowStream
    {
        $this->ensureConnected();
        $stream = self::$exportStreams[$name] ?? [];

        if ($stream instanceof Throwable) {
            throw $stream;
        }

        if ($stream instanceof ExportRowStream) {
            return $stream;
        }

        return new ExportRowStream([new ExportColumn('id', numeric: true)], $stream instanceof Closure ? $stream() : $stream);
    }

    public function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    private function ensureConnected(): void
    {
        if (! $this->connected) {
            throw new NotConnectedException('Not connected.');
        }
    }
}
