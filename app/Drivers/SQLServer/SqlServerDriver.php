<?php

declare(strict_types=1);

namespace App\Drivers\SQLServer;

use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\DriverCapabilities;
use App\Data\Database\Metadata\ColumnInfo;
use App\Data\Database\Metadata\DatabaseInfo;
use App\Data\Database\Metadata\ForeignKeyInfo;
use App\Data\Database\Metadata\IndexInfo;
use App\Data\Database\Metadata\RoutineInfo;
use App\Data\Database\Metadata\SchemaInfo;
use App\Data\Database\Metadata\TableInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Metadata\TriggerInfo;
use App\Data\Database\Query\BinaryValue;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\QueryResult;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Database\Records\BoundStatement;
use App\Data\Database\Records\DataColumn;
use App\Data\Database\Records\RowChange;
use App\Drivers\Pdo\AbstractPdoDriver;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\DriverFeature;
use App\Enums\SslMode;
use App\Exceptions\Database\AuthenticationFailedException;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\ConnectionNotAllowedException;
use App\Exceptions\Database\ConnectionTimeoutException;
use App\Exceptions\Database\DatabaseConnectionException;
use App\Exceptions\Database\NotConnectedException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\UnsupportedFeatureException;
use Closure;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Microsoft SQL Server 2016 SP1 and later, through Microsoft's pdo_sqlsrv (ODBC Driver
 * 17/18). SQL logins only.
 *
 * - A connection reads every database the login may open: catalogue queries use
 *   three-part names ([db].sys.objects).
 * - A user script is split into batches on GO lines (SqlDialect::$goBatches); a batch is
 *   sent whole and every result set it returns is read.
 * - SQL Server has no read-only transaction: user SQL with QueryOptions::$readOnly is
 *   refused. Statements this driver builds (table pages, counts) run without it.
 * - TLS: Encrypt / TrustServerCertificate; verification uses the system trust store
 *   (ODBC Driver 17 takes no CA file).
 */
class SqlServerDriver extends AbstractPdoDriver
{
    use SqlServerObjectEditing;
    use SqlServerRowExport;
    use SqlServerRowImport;
    use SqlServerSchemaEditing;

    public const READ_ONLY_REFUSAL = 'SQL Server cannot run a statement in read-only mode. Running SQL here needs the Modify records or Modify schemas permission.';

    /** 2016 SP1: CREATE OR ALTER, and features the other editions share. */
    private const MIN_VERSION = '13.0.4001';

    /** At most this many result sets of one batch are kept. */
    private const MAX_RESULT_SETS = 20;

    private const SYSTEM_SCHEMAS = [
        'sys', 'INFORMATION_SCHEMA', 'guest', 'db_owner', 'db_accessadmin', 'db_securityadmin', 'db_ddladmin',
        'db_backupoperator', 'db_datareader', 'db_datawriter', 'db_denydatareader', 'db_denydatawriter',
    ];

    private const REFERENTIAL_ACTIONS = ['NO_ACTION' => 'NO ACTION', 'CASCADE' => 'CASCADE', 'SET_NULL' => 'SET NULL', 'SET_DEFAULT' => 'SET DEFAULT'];

    private const BINARY_TYPES = ['binary', 'varbinary', 'image', 'timestamp', 'rowversion', 'udt', 'geography', 'geometry', 'hierarchyid'];

    private string $currentDatabase = 'master';

    private string $currentSchema = 'dbo';

    /** KILL needs ALTER ANY CONNECTION; checking the session first needs VIEW SERVER STATE. */
    private bool $canCancel = false;

    private SslMode $tlsMode = SslMode::Require;

    /** @var array<string, string|null> codePageOf() answers, by collation. */
    private array $codePages = [];

    /** @var array<string, array<string, string>> Column types of tables whose rows were changed. */
    private array $rowChangeTypes = [];

    public function type(): DatabaseType
    {
        return DatabaseType::SQLServer;
    }

    public function capabilities(): DriverCapabilities
    {
        return new DriverCapabilities([
            DriverFeature::Schemas,
            DriverFeature::MultipleDatabases,
            DriverFeature::Transactions,
            DriverFeature::TransactionalDdl,
            DriverFeature::Savepoints,
            DriverFeature::RecordEditing,
            DriverFeature::SchemaEditing,
            DriverFeature::ObjectEditing,
            DriverFeature::DataExport,
            DriverFeature::DataImport,
            ...($this->canCancel ? [DriverFeature::QueryCancellation] : []),
            DriverFeature::StoredProcedures,
            DriverFeature::StoredFunctions,
            DriverFeature::Triggers,
            DriverFeature::Ssl,
        ], 128);
    }

    /**
     * @throws ConnectionFailedException When the server is older than SQL Server 2016 SP1.
     */
    public static function ensureVersion(string $productVersion): void
    {
        if (version_compare($productVersion, self::MIN_VERSION, '<')) {
            throw new ConnectionFailedException(sprintf('SQL Server 2016 SP1 (%s) or later is required; this server is %s.', self::MIN_VERSION, $productVersion));
        }
    }

    public function executeQuery(string $sql, array $bindings = [], ?QueryOptions $options = null): QueryResult
    {
        $options ??= new QueryOptions(timeoutSeconds: $this->config->queryTimeoutSeconds ?? 30);
        $pdo = $this->pdo();
        $started = hrtime(true);
        $succeeded = false;

        try {
            $this->beginStatement($options);
            // Sent as written (SQLExecDirect): a batch may hold several statements.
            $statement = $pdo->prepare($sql, [PDO::SQLSRV_ATTR_DIRECT_QUERY => true]);
            $this->bind($statement, $bindings);
            $statement->execute();
            $result = $this->readBatch($statement, $options, $started);
            $succeeded = true;

            return $result;
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, $options);
        } finally {
            $this->safelyEndStatement($options, $succeeded);
        }
    }

    /**
     * Table pages are SELECTs this driver builds with bound values: they run without the
     * read-only flag, which SQL Server cannot honour.
     */
    public function getTableData(TableReference $table, TableDataRequest $request, ?QueryOptions $options = null): QueryResult
    {
        return parent::getTableData($table, $request, $options === null ? null : new QueryOptions($options->maxRows, $options->timeoutSeconds, false));
    }

    public function inTransaction(): bool
    {
        try {
            $count = $this->firstRow('SELECT @@TRANCOUNT')[0] ?? 0;
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }

        return is_numeric($count) && (int) $count > 0;
    }

    /**
     * "spid:login time (ms since the epoch)": spids are reused, the login time tells
     * sessions apart, so cancelSession() never ends a later session with the same spid.
     */
    public function sessionId(): ?string
    {
        try {
            $row = $this->firstRow("SELECT @@SPID, DATEDIFF_BIG(MILLISECOND, '19700101', login_time) FROM sys.dm_exec_sessions WHERE session_id = @@SPID");
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }

        return isset($row[0], $row[1]) && is_numeric($row[0]) && is_numeric($row[1]) ? $row[0].':'.$row[1] : null;
    }

    /**
     * SQL Server cannot interrupt another session's statement without ending the
     * session: KILL rolls back its transaction and closes it.
     */
    public function cancelSession(string $sessionId): bool
    {
        if (! $this->canCancel) {
            throw UnsupportedFeatureException::feature($this->type(), DriverFeature::QueryCancellation);
        }

        if (preg_match('/^(\d{1,5}):(\d{1,20})$/', $sessionId, $parts) !== 1) {
            throw new QueryExecutionException('Invalid session id.');
        }

        try {
            $statement = $this->pdo()->prepare("SELECT COUNT(*) FROM sys.dm_exec_sessions WHERE session_id = ? AND DATEDIFF_BIG(MILLISECOND, '19700101', login_time) = ?");
            $statement->bindValue(1, (int) $parts[1], PDO::PARAM_INT);
            $statement->bindValue(2, $parts[2], PDO::PARAM_STR);
            $statement->execute();
            $found = (int) $statement->fetchColumn() === 1;
            $statement->closeCursor();

            if (! $found) {
                return false;
            }

            $this->pdo()->exec('KILL '.(int) $parts[1]);

            return true;
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }
    }

    /**
     * The code page of a collation's char/varchar data ("CP1252"), or null when no
     * conversion applies: UTF-8 collations, Unicode-only collations and unknown names.
     * Values for nchar/nvarchar never need one.
     */
    public function codePageOf(string $collation): ?string
    {
        if (! array_key_exists($collation, $this->codePages)) {
            try {
                $statement = $this->pdo()->prepare("SELECT CAST(COLLATIONPROPERTY(?, 'CodePage') AS int)");
                $statement->execute([$collation]);
                $page = $statement->fetchColumn();
                $statement->closeCursor();
            } catch (PDOException $exception) {
                throw $this->classifyStatementError($exception, null);
            }

            $page = is_numeric($page) ? (int) $page : 0;
            $this->codePages[$collation] = $page === 0 || $page === 65001 ? null : 'CP'.$page;
        }

        return $this->codePages[$collation];
    }

    public function columnReadOnlyReason(string $dataType, bool $autoIncrement): ?string
    {
        if ($autoIncrement) {
            return 'identity';
        }

        return match (strtolower((string) preg_replace('/\(.*$/', '', $dataType))) {
            'timestamp', 'rowversion' => 'rowversion',
            'xml' => 'xml',
            'geography', 'geometry', 'hierarchyid', 'sql_variant' => 'shown as text',
            'image' => 'binary',
            default => null,
        };
    }

    public function valueProblem(DataColumn $column, string $value): ?string
    {
        $type = strtolower((string) preg_replace('/\(.*$/', '', $column->dataType));
        $codePage = in_array($type, ['char', 'varchar', 'text'], true) && $column->collation !== null ? $this->codePageOf($column->collation) : null;

        return SqlServerValues::check($value, $column->dataType, $column->collation, $codePage);
    }

    public function quoteIdentifier(string $identifier): string
    {
        return '['.str_replace(']', ']]', $identifier).']';
    }

    public function getDatabases(): array
    {
        $rows = $this->select('SELECT name, database_id, collation_name FROM sys.databases WHERE HAS_DBACCESS(name) = 1 ORDER BY name');

        return array_map(static fn (array $row): DatabaseInfo => new DatabaseInfo(
            name: (string) $row['name'],
            isSystem: (int) $row['database_id'] <= 4,
            collation: is_string($row['collation_name']) ? $row['collation_name'] : null,
        ), $rows);
    }

    public function getSchemas(string $database): array
    {
        $db = $this->quoteIdentifier($database);
        $rows = $this->select(
            "SELECT s.name, p.name AS owner FROM {$db}.sys.schemas s
             LEFT JOIN {$db}.sys.database_principals p ON p.principal_id = s.principal_id
             ORDER BY s.name",
        );

        return array_map(static fn (array $row): SchemaInfo => new SchemaInfo(
            name: (string) $row['name'],
            isSystem: in_array($row['name'], self::SYSTEM_SCHEMAS, true),
            owner: is_string($row['owner']) ? $row['owner'] : null,
        ), $rows);
    }

    public function getTables(string $database, ?string $schema = null): array
    {
        $db = $this->quoteIdentifier($database);
        $schema ??= $this->currentSchema;
        $rows = $this->select(
            "SELECT o.name, o.type, CAST(ep.value AS nvarchar(4000)) AS comment,
                    (SELECT SUM(p.rows) FROM {$db}.sys.partitions p WHERE p.object_id = o.object_id AND p.index_id IN (0, 1)) AS row_estimate
             FROM {$db}.sys.objects o
             JOIN {$db}.sys.schemas s ON s.schema_id = o.schema_id
             LEFT JOIN {$db}.sys.extended_properties ep ON ep.class = 1 AND ep.major_id = o.object_id AND ep.minor_id = 0 AND ep.name = 'MS_Description'
             WHERE s.name = ? AND o.type IN ('U', 'V') AND o.is_ms_shipped = 0
             ORDER BY o.name",
            [$schema],
        );

        return array_map(static function (array $row) use ($schema): TableInfo {
            $view = trim((string) $row['type']) === 'V';

            return new TableInfo(
                name: (string) $row['name'],
                schema: $schema,
                kind: $view ? DatabaseObjectType::View : DatabaseObjectType::Table,
                comment: is_string($row['comment']) ? $row['comment'] : null,
                rowEstimate: ! $view && is_numeric($row['row_estimate']) ? (int) $row['row_estimate'] : null,
            );
        }, $rows);
    }

    public function getColumns(TableReference $table): array
    {
        $db = $this->databaseOf($table);
        $rows = $this->select(
            "SELECT c.name, c.column_id, t.name AS type_name, c.max_length, c.precision, c.scale, c.is_nullable,
                    c.is_identity, cc.definition AS computed, dc.definition AS default_value, c.collation_name,
                    CAST(ep.value AS nvarchar(4000)) AS comment,
                    CASE WHEN EXISTS (
                        SELECT 1 FROM {$db}.sys.index_columns ic
                        JOIN {$db}.sys.indexes i ON i.object_id = ic.object_id AND i.index_id = ic.index_id
                        WHERE i.is_primary_key = 1 AND ic.object_id = c.object_id AND ic.column_id = c.column_id
                    ) THEN 1 ELSE 0 END AS is_primary
             FROM {$db}.sys.columns c
             JOIN {$db}.sys.types t ON t.user_type_id = c.user_type_id
             LEFT JOIN {$db}.sys.computed_columns cc ON cc.object_id = c.object_id AND cc.column_id = c.column_id
             LEFT JOIN {$db}.sys.default_constraints dc ON dc.object_id = c.default_object_id
             LEFT JOIN {$db}.sys.extended_properties ep ON ep.class = 1 AND ep.major_id = c.object_id AND ep.minor_id = c.column_id AND ep.name = 'MS_Description'
             WHERE c.object_id = OBJECT_ID(?)
             ORDER BY c.column_id",
            [$this->qualifiedTableName($table)],
        );

        return array_map(function (array $row): ColumnInfo {
            $type = strtolower((string) $row['type_name']);
            [$dataType, $length, $precision, $scale] = $this->describeType($type, (int) $row['max_length'], (int) $row['precision'], (int) $row['scale']);
            $computed = is_string($row['computed']) ? $row['computed'] : null;

            return new ColumnInfo(
                name: (string) $row['name'],
                position: (int) $row['column_id'],
                dataType: $dataType,
                nullable: (bool) (int) $row['is_nullable'],
                defaultExpression: is_string($row['default_value']) ? $row['default_value'] : null,
                autoIncrement: (bool) (int) $row['is_identity'],
                primaryKey: (bool) (int) $row['is_primary'],
                length: $length,
                precision: $precision,
                scale: $scale,
                collation: is_string($row['collation_name']) ? $row['collation_name'] : null,
                comment: is_string($row['comment']) ? $row['comment'] : null,
                generationExpression: $computed,
            );
        }, $rows);
    }

    public function getIndexes(TableReference $table): array
    {
        $db = $this->databaseOf($table);
        $rows = $this->select(
            "SELECT i.name, i.is_unique, i.is_primary_key, i.type_desc, i.filter_definition, c.name AS column_name, ic.is_included_column
             FROM {$db}.sys.indexes i
             JOIN {$db}.sys.index_columns ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id
             JOIN {$db}.sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
             WHERE i.object_id = OBJECT_ID(?) AND i.type > 0 AND i.name IS NOT NULL
             ORDER BY i.name, ic.is_included_column, ic.key_ordinal, ic.index_column_id",
            [$this->qualifiedTableName($table)],
        );

        /** @var array<string, IndexInfo> $indexes */
        $indexes = [];

        foreach ($rows as $row) {
            $name = (string) $row['name'];
            $existing = $indexes[$name] ?? null;
            $included = (int) $row['is_included_column'] === 1;
            $indexes[$name] = new IndexInfo(
                name: $name,
                columns: $included ? ($existing->columns ?? []) : [...($existing->columns ?? []), (string) $row['column_name']],
                unique: (bool) (int) $row['is_unique'],
                primary: (bool) (int) $row['is_primary_key'],
                method: is_string($row['type_desc']) ? $row['type_desc'] : null,
                predicate: is_string($row['filter_definition']) ? $row['filter_definition'] : null,
                included: $included ? [...($existing->included ?? []), (string) $row['column_name']] : ($existing->included ?? []),
            );
        }

        return array_values($indexes);
    }

    public function getForeignKeys(TableReference $table): array
    {
        $db = $this->databaseOf($table);
        $rows = $this->select(
            "SELECT fk.name, pc.name AS column_name, rs.name AS ref_schema, rt.name AS ref_table, rc.name AS ref_column,
                    fk.update_referential_action_desc AS on_update, fk.delete_referential_action_desc AS on_delete
             FROM {$db}.sys.foreign_keys fk
             JOIN {$db}.sys.foreign_key_columns fkc ON fkc.constraint_object_id = fk.object_id
             JOIN {$db}.sys.columns pc ON pc.object_id = fkc.parent_object_id AND pc.column_id = fkc.parent_column_id
             JOIN {$db}.sys.objects rt ON rt.object_id = fkc.referenced_object_id
             JOIN {$db}.sys.schemas rs ON rs.schema_id = rt.schema_id
             JOIN {$db}.sys.columns rc ON rc.object_id = fkc.referenced_object_id AND rc.column_id = fkc.referenced_column_id
             WHERE fk.parent_object_id = OBJECT_ID(?)
             ORDER BY fk.name, fkc.constraint_column_id",
            [$this->qualifiedTableName($table)],
        );

        /** @var array<string, array{columns: list<string>, refColumns: list<string>, ref: TableReference, onUpdate: string|null, onDelete: string|null}> $keys */
        $keys = [];
        $database = $table->database ?? $this->currentDatabase;

        foreach ($rows as $row) {
            $key = (string) $row['name'];
            $keys[$key] ??= [
                'columns' => [],
                'refColumns' => [],
                'ref' => new TableReference((string) $row['ref_table'], (string) $row['ref_schema'], $database),
                'onUpdate' => self::REFERENTIAL_ACTIONS[(string) $row['on_update']] ?? null,
                'onDelete' => self::REFERENTIAL_ACTIONS[(string) $row['on_delete']] ?? null,
            ];
            $keys[$key]['columns'][] = (string) $row['column_name'];
            $keys[$key]['refColumns'][] = (string) $row['ref_column'];
        }

        $result = [];

        foreach ($keys as $name => $info) {
            $result[] = new ForeignKeyInfo($name, $info['columns'], $info['ref'], $info['refColumns'], $info['onUpdate'], $info['onDelete']);
        }

        return $result;
    }

    public function getRoutines(string $database, ?string $schema = null): array
    {
        $db = $this->quoteIdentifier($database);
        $schema ??= $this->currentSchema;
        $routines = $this->select(
            "SELECT o.object_id, o.name, o.type, CAST(ep.value AS nvarchar(4000)) AS comment
             FROM {$db}.sys.objects o
             JOIN {$db}.sys.schemas s ON s.schema_id = o.schema_id
             LEFT JOIN {$db}.sys.extended_properties ep ON ep.class = 1 AND ep.major_id = o.object_id AND ep.minor_id = 0 AND ep.name = 'MS_Description'
             WHERE s.name = ? AND o.type IN ('P', 'PC', 'FN', 'IF', 'TF', 'FS', 'FT') AND o.is_ms_shipped = 0
             ORDER BY o.name",
            [$schema],
        );
        $parameters = $this->select(
            "SELECT p.object_id, p.parameter_id, p.name, t.name AS type_name, p.max_length, p.precision, p.scale, p.is_output
             FROM {$db}.sys.parameters p
             JOIN {$db}.sys.objects o ON o.object_id = p.object_id
             JOIN {$db}.sys.schemas s ON s.schema_id = o.schema_id
             JOIN {$db}.sys.types t ON t.user_type_id = p.user_type_id
             WHERE s.name = ? AND o.type IN ('P', 'PC', 'FN', 'IF', 'TF', 'FS', 'FT')
             ORDER BY p.object_id, p.parameter_id",
            [$schema],
        );

        /** @var array<string, array{arguments: list<string>, returns: string|null}> $byObject */
        $byObject = [];

        foreach ($parameters as $parameter) {
            $id = (string) $parameter['object_id'];
            $byObject[$id] ??= ['arguments' => [], 'returns' => null];
            [$type] = $this->describeType(strtolower((string) $parameter['type_name']), (int) $parameter['max_length'], (int) $parameter['precision'], (int) $parameter['scale']);

            if ((int) $parameter['parameter_id'] === 0) {
                $byObject[$id]['returns'] = $type;
            } else {
                $byObject[$id]['arguments'][] = $parameter['name'].' '.$type.((int) $parameter['is_output'] === 1 ? ' OUTPUT' : '');
            }
        }

        return array_map(static function (array $row) use ($schema, $byObject): RoutineInfo {
            $type = trim((string) $row['type']);
            $id = (string) $row['object_id'];

            return new RoutineInfo(
                name: (string) $row['name'],
                schema: $schema,
                kind: in_array($type, ['P', 'PC'], true) ? DatabaseObjectType::Procedure : DatabaseObjectType::Function,
                specificName: $id,
                arguments: implode(', ', $byObject[$id]['arguments'] ?? []),
                returnType: in_array($type, ['IF', 'TF', 'FT'], true) ? 'TABLE' : ($byObject[$id]['returns'] ?? null),
                language: in_array($type, ['PC', 'FS', 'FT'], true) ? 'CLR' : 'T-SQL',
                comment: is_string($row['comment']) ? $row['comment'] : null,
            );
        }, $routines);
    }

    public function getTriggers(string $database, ?string $schema = null): array
    {
        $db = $this->quoteIdentifier($database);
        $schema ??= $this->currentSchema;
        $rows = $this->select(
            "SELECT tr.name, t.name AS table_name, tr.is_instead_of_trigger, tr.is_disabled, te.type_desc AS event
             FROM {$db}.sys.triggers tr
             JOIN {$db}.sys.objects t ON t.object_id = tr.parent_id
             JOIN {$db}.sys.schemas s ON s.schema_id = t.schema_id
             LEFT JOIN {$db}.sys.trigger_events te ON te.object_id = tr.object_id
             WHERE tr.parent_class = 1 AND s.name = ?
             ORDER BY tr.name, t.name, te.type",
            [$schema],
        );

        /** @var array<string, array{name: string, table: string, instead: bool, disabled: bool, events: list<string>}> $triggers */
        $triggers = [];

        foreach ($rows as $row) {
            $key = $row['table_name']."\0".$row['name'];
            $triggers[$key] ??= [
                'name' => (string) $row['name'],
                'table' => (string) $row['table_name'],
                'instead' => (bool) (int) $row['is_instead_of_trigger'],
                'disabled' => (bool) (int) $row['is_disabled'],
                'events' => [],
            ];

            if (is_string($row['event'])) {
                $triggers[$key]['events'][] = $row['event'];
            }
        }

        return array_values(array_map(static fn (array $trigger): TriggerInfo => new TriggerInfo(
            name: $trigger['name'],
            schema: $schema,
            table: $trigger['table'],
            timing: $trigger['instead'] ? 'INSTEAD OF' : 'AFTER',
            events: $trigger['events'],
            enabled: ! $trigger['disabled'],
        ), $triggers));
    }

    public function getRoutineDefinition(string $database, ?string $schema, DatabaseObjectType $kind, string $specificName): ?string
    {
        // An object_id is a 32-bit integer; anything else cannot name a routine.
        if (preg_match('/^-?\d{1,10}$/', $specificName) !== 1) {
            return null;
        }

        $db = $this->quoteIdentifier($database);
        $types = $kind === DatabaseObjectType::Procedure ? "('P')" : "('FN', 'IF', 'TF')";
        $rows = $this->select(
            "SELECT m.definition, CASE WHEN m.object_id IS NULL THEN 0 ELSE 1 END AS has_module
             FROM {$db}.sys.objects o
             JOIN {$db}.sys.schemas s ON s.schema_id = o.schema_id
             LEFT JOIN {$db}.sys.sql_modules m ON m.object_id = o.object_id
             WHERE o.object_id = ? AND s.name = ? AND o.type IN {$types}",
            [(int) $specificName, $schema ?? $this->currentSchema],
        );

        return $rows === [] ? null : $this->moduleText($rows[0]);
    }

    public function getTriggerDefinition(string $database, ?string $schema, string $table, string $name): ?string
    {
        $db = $this->quoteIdentifier($database);
        $rows = $this->select(
            "SELECT m.definition, CASE WHEN m.object_id IS NULL THEN 0 ELSE 1 END AS has_module
             FROM {$db}.sys.triggers tr
             JOIN {$db}.sys.objects t ON t.object_id = tr.parent_id
             JOIN {$db}.sys.schemas s ON s.schema_id = t.schema_id
             LEFT JOIN {$db}.sys.sql_modules m ON m.object_id = tr.object_id
             WHERE s.name = ? AND t.name = ? AND tr.name = ?",
            [$schema ?? $this->currentSchema, $table, $name],
        );

        return $rows === [] ? null : $this->moduleText($rows[0]);
    }

    protected function createPdo(ConnectionConfig $config): PDO
    {
        $mode = $config->ssl->mode ?? SslMode::Require;
        // A stored "prefer" (the old default) connects as "require": every SQL Server has a certificate.
        $this->tlsMode = $mode === SslMode::Prefer ? SslMode::Require : $mode;

        if ($config->tunnel !== null && $this->tlsMode === SslMode::VerifyFull) {
            throw new ConnectionNotAllowedException(DatabaseType::TUNNEL_VERIFY_FULL_MESSAGE);
        }

        $this->ensureReachable((string) $config->connectHost(), $config->connectPort() ?? 1433, $config->connectTimeoutSeconds);

        $parts = [
            'Server' => 'tcp:'.$this->dsnValue((string) $config->connectHost()).','.($config->connectPort() ?? 1433),
            'LoginTimeout' => (string) $config->connectTimeoutSeconds,
            'APP' => '{DB Studio}',
            // Without MARS a transaction begun in one batch stays open for the next.
            'MultipleActiveResultSets' => 'false',
            ...match ($this->tlsMode) {
                SslMode::Disable => ['Encrypt' => 'no'],
                SslMode::VerifyCa, SslMode::VerifyFull => ['Encrypt' => 'yes', 'TrustServerCertificate' => 'no'],
                default => ['Encrypt' => 'yes', 'TrustServerCertificate' => 'yes'],
            },
        ];

        if ($config->database !== null && $config->database !== '') {
            $parts['Database'] = '{'.str_replace('}', '}}', $this->dsnValue($config->database)).'}';
        }

        $dsn = 'sqlsrv:'.implode(';', array_map(static fn (string $key, string $value): string => $key.'='.$value, array_keys($parts), $parts));

        return new PDO($dsn, $config->username, $config->password(), [
            PDO::SQLSRV_ATTR_ENCODING => PDO::SQLSRV_ENCODING_UTF8,
            // Numbers arrive as text and are typed here (exact decimals, bigint beyond 2^53).
            PDO::SQLSRV_ATTR_FETCHES_NUMERIC_TYPE => false,
        ]);
    }

    protected function afterConnect(ConnectionConfig $config): void
    {
        $row = $this->firstRow(
            "SELECT CAST(SERVERPROPERTY('ProductVersion') AS nvarchar(128)), CAST(SERVERPROPERTY('Edition') AS nvarchar(128)),
                    DB_NAME(), SCHEMA_NAME(),
                    HAS_PERMS_BY_NAME(NULL, NULL, 'ALTER ANY CONNECTION'), HAS_PERMS_BY_NAME(NULL, NULL, 'VIEW SERVER STATE')",
        ) ?? [];
        $version = is_string($row[0] ?? null) ? $row[0] : '0';
        self::ensureVersion($version);

        $this->serverVersion = 'Microsoft SQL Server '.$version.(is_string($row[1] ?? null) ? ' ('.$row[1].')' : '');
        $this->currentDatabase = is_string($row[2] ?? null) ? $row[2] : 'master';
        $this->currentSchema = is_string($row[3] ?? null) ? $row[3] : 'dbo';
        $this->canCancel = (int) ($row[4] ?? 0) === 1 && (int) ($row[5] ?? 0) === 1;

        $lockTimeout = max(1, $config->queryTimeoutSeconds) * 1000;
        $this->pdo()->exec(
            'SET ANSI_NULLS ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; '
            .'SET QUOTED_IDENTIFIER ON; SET NUMERIC_ROUNDABORT OFF; SET XACT_ABORT OFF; SET NOCOUNT OFF; SET LOCK_TIMEOUT '.$lockTimeout,
        );
    }

    protected function classifyConnectError(PDOException $exception): DatabaseConnectionException
    {
        $info = $exception->errorInfo ?? [];
        $code = (int) ($info[1] ?? 0);
        $state = (string) ($info[0] ?? '');
        $message = $this->engineMessage($exception);
        $lower = strtolower($message);
        // ODBC lists every server message: [state, code, text, state, code, text, ...].
        $codes = [];

        for ($index = 1; $index < count($info); $index += 3) {
            $codes[] = (int) $info[$index];
        }

        $databaseMessage = in_array(4060, $codes, true) ? $this->odbcText((string) ($info[array_search(4060, $codes, true) * 3 + 2] ?? '')) : null;

        return match (true) {
            // "Cannot open database … requested by the login" comes with a "Login failed" first.
            $databaseMessage !== null => new ConnectionFailedException($databaseMessage),
            in_array($code, [18456, 18452, 18470, 18486, 18487, 18488], true) => new AuthenticationFailedException($message),
            str_contains($lower, 'ssl provider') || str_contains($lower, 'certificate') => new ConnectionFailedException(
                $this->tlsMode === SslMode::VerifyFull || $this->tlsMode === SslMode::VerifyCa
                    ? 'The TLS connection failed: the server certificate is not trusted by the web server, or does not name the host. '.$message
                    : 'The TLS connection failed. '.$message,
            ),
            $state === 'HYT00' && ! str_contains($lower, 'actively refused') && ! str_contains($lower, 'could not open a connection') => new ConnectionTimeoutException('The database server did not respond before the connection timeout.'),
            default => new ConnectionFailedException($message),
        };
    }

    protected function isEncrypted(): bool
    {
        try {
            $value = $this->firstRow('SELECT TOP 1 encrypt_option FROM sys.dm_exec_connections WHERE session_id = @@SPID AND parent_connection_id IS NULL')[0] ?? null;

            if (is_string($value)) {
                return strtoupper($value) === 'TRUE';
            }
        } catch (PDOException) {
            // Without VIEW SERVER STATE: Encrypt=yes makes the client refuse a clear-text connection.
        }

        return $this->tlsMode !== SslMode::Disable;
    }

    protected function beginStatement(QueryOptions $options): void
    {
        if ($options->readOnly) {
            throw new UnsupportedFeatureException(self::READ_ONLY_REFUSAL);
        }

        $this->pdo()->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, max(1, $options->timeoutSeconds));
    }

    protected function endStatement(QueryOptions $options, bool $succeeded): void {}

    protected function isTimeout(PDOException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === 'HYT00' || (int) ($exception->errorInfo[1] ?? 0) === 1222;
    }

    protected function isConnectionLost(PDOException $exception): bool
    {
        $state = (string) ($exception->errorInfo[0] ?? '');

        return in_array($state, ['08S01', '08S02', '08003', '08001'], true)
            || str_contains(strtolower($exception->getMessage()), 'communication link failure');
    }

    protected function qualifiedTableName(TableReference $table): string
    {
        return $this->quoteIdentifier($table->database ?? $this->currentDatabase).'.'
            .$this->quoteIdentifier($table->schema ?? $this->currentSchema).'.'
            .$this->quoteIdentifier($table->name);
    }

    protected function engineMessage(PDOException $exception): string
    {
        $message = $this->odbcText(parent::engineMessage($exception));

        return $message !== '' ? $message : 'The database server returned an error.';
    }

    /**
     * "[Microsoft][ODBC Driver 17 for SQL Server][SQL Server]Login failed…" without the
     * bracketed source prefixes.
     */
    private function odbcText(string $message): string
    {
        return trim((string) preg_replace('/^(?:\[[^\]]*\]\s*)+/', '', $message));
    }

    protected function beginTransactionSql(): string
    {
        return 'BEGIN TRANSACTION';
    }

    protected function textExpression(string $quotedColumn): string
    {
        return 'CAST('.$quotedColumn.' AS NVARCHAR(MAX))';
    }

    /**
     * A trigger without SET NOCOUNT ON adds its own row counts to the statement's, so the
     * statement selects its own count (@@ROWCOUNT is the firing statement's after a trigger).
     */
    public function rowChangeStatement(TableReference $table, RowChange $change): BoundStatement
    {
        $statement = parent::rowChangeStatement($table, $change);

        return new BoundStatement($statement->sql.";\nSELECT @@ROWCOUNT AS [affected];", $statement->bindings, selectsRowCount: true);
    }

    /**
     * datetime and smalldatetime read "2024-02-03 10:00:00" by the session's DATEFORMAT
     * (a British login gets 2 March); datetime2 reads it as ISO for every login, and the
     * cast back rounds as storing does, so keys compare equal.
     */
    protected function rowChangeValue(TableReference $table, string $column, bool|int|float|string|null $value, Closure $param): string
    {
        $sql = $param($value);

        if (! is_string($value)) {
            return $sql;
        }

        $type = $this->rowChangeTypes($table)[$column] ?? null;

        return $type === 'datetime' || $type === 'smalldatetime' ? sprintf('CAST(CAST(%s AS datetime2(7)) AS %s)', $sql, $type) : $sql;
    }

    protected function literal(bool|int|float|string|null $value): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $value ? '1' : '0',
            is_int($value) => (string) $value,
            is_float($value) && is_finite($value) => var_export($value, true),
            default => "N'".str_replace("'", "''", (string) $value)."'",
        };
    }

    /**
     * Spatial and hierarchy values are shown as their text form (read-only), sql_variant as
     * its value converted to nvarchar.
     */
    protected function selectExpression(ColumnInfo $column): string
    {
        $name = $this->quoteIdentifier($column->name);

        return match (strtolower($column->dataType)) {
            'geography', 'geometry', 'hierarchyid' => $name.'.ToString() AS '.$name,
            'sql_variant' => 'CAST('.$name.' AS nvarchar(4000)) AS '.$name,
            default => $name,
        };
    }

    protected function pagedSql(string $query, string $order, int $limit, int $offset): array
    {
        // OFFSET … FETCH needs an ORDER BY; without a sort the server's order is used.
        return [$query.($order === '' ? ' ORDER BY (SELECT NULL)' : $order).' OFFSET ? ROWS FETCH NEXT ? ROWS ONLY', [$offset, $limit]];
    }

    protected function nativeTypeOf(array $meta): ?string
    {
        $type = $meta['sqlsrv:decl_type'] ?? null;

        // An IDENTITY column is declared "int identity".
        return is_string($type) && $type !== '' ? strtolower((string) preg_replace('/\s+identity$/i', '', $type)) : null;
    }

    /**
     * Column => lower-case data type of a table, read once per table for this connection.
     *
     * @return array<string, string>
     *
     * @throws NotConnectedException
     * @throws QueryExecutionException
     */
    private function rowChangeTypes(TableReference $table): array
    {
        $key = implode("\0", [$table->database ?? '', $table->schema ?? '', $table->name]);

        return $this->rowChangeTypes[$key] ??= array_column(
            array_map(static fn (ColumnInfo $column): array => [$column->name, strtolower($column->dataType)], $this->getColumns($table)),
            1,
            0,
        );
    }

    /**
     * Rows of the current result set, typed from the declared type. pdo_sqlsrv already
     * returns binary columns as their bytes with FETCH_NUM. Columns are not bound with
     * bindColumn: a binding outlives its result set, so a narrower set after a wider one
     * would fail with "Invalid column index".
     */
    protected function readRowset(PDOStatement $statement, QueryOptions $options, int $startedNs): QueryResult
    {
        $count = $statement->columnCount();
        $columns = $this->resultColumns($statement, $count);
        $types = array_map(static fn ($column): ?string => $column->nativeType, $columns);
        $rows = [];
        $truncated = false;

        while (($fetched = $statement->fetch(PDO::FETCH_NUM)) !== false) {
            if (count($rows) >= $options->maxRows) {
                $truncated = true;
                break;
            }

            $row = [];

            /** @var list<mixed> $fetched */
            foreach ($fetched as $index => $value) {
                $row[] = $this->typed($value, $types[$index] ?? null);
            }

            $rows[] = $row;
        }

        return new QueryResult($columns, $rows, $this->elapsedMs($startedNs), truncated: $truncated);
    }

    /**
     * Every result of a batch: the first result set is the result, the others follow
     * in moreResults; row counts add up; PRINT and other informational messages are
     * kept where pdo_sqlsrv reports them.
     */
    private function readBatch(PDOStatement $statement, QueryOptions $options, int $startedNs): QueryResult
    {
        $results = [];
        $affected = null;
        $messages = [];
        $dropped = false;

        do {
            $this->collectMessage($statement, $messages);

            if ($statement->columnCount() > 0) {
                if (count($results) < self::MAX_RESULT_SETS) {
                    $results[] = $this->readRowset($statement, $options, $startedNs);
                } else {
                    $dropped = true;
                }
            } else {
                // pdo_sqlsrv reports -1 for a statement without a row count (SET, PRINT, DDL).
                /** @var int $count The stubs say 0 or more; pdo_sqlsrv also returns -1. */
                $count = $statement->rowCount();
                $affected = $count === -1 ? $affected : ($affected ?? 0) + $count;
            }
        } while ($statement->nextRowset());

        $this->collectMessage($statement, $messages);
        $statement->closeCursor();

        if ($dropped) {
            $messages[] = sprintf('Only the first %d result sets of the batch are shown.', self::MAX_RESULT_SETS);
        }

        $elapsed = $this->elapsedMs($startedNs);

        if ($results === []) {
            return new QueryResult([], [], $elapsed, $affected, messages: $messages);
        }

        $first = array_shift($results);

        return new QueryResult($first->columns, $first->rows, $elapsed, $affected, $first->truncated, null, $messages, $results);
    }

    /**
     * @param  list<string>  $messages
     */
    private function collectMessage(PDOStatement $statement, array &$messages): void
    {
        $info = $statement->errorInfo();

        if (($info[0] ?? null) === '01000' && is_string($info[2] ?? null)) {
            $message = $this->odbcText($info[2]);

            if ($message !== '' && end($messages) !== $message) {
                $messages[] = $message;
            }
        }
    }

    private function typed(mixed $value, ?string $type): bool|int|float|string|BinaryValue|null
    {
        if ($value === null) {
            return null;
        }

        if (in_array($type, self::BINARY_TYPES, true)) {
            return BinaryValue::fromBytes(is_string($value) ? $value : '');
        }

        if (! is_string($value)) {
            return $this->values->convert($value, $type);
        }

        return match ($type) {
            'int', 'smallint', 'tinyint' => (int) $value,
            // Beyond 2^53 a JavaScript number would change the value: keep the text.
            'bigint' => abs((float) $value) <= 9007199254740991 ? (int) $value : $value,
            'bit' => $value === '1',
            default => $this->values->convert($value, $type),
        };
    }

    /**
     * The SQL type as written in DDL, and length / precision / scale.
     *
     * @return array{string, int|null, int|null, int|null}
     */
    private function describeType(string $type, int $maxLength, int $precision, int $scale): array
    {
        return match ($type) {
            'char', 'varchar', 'binary', 'varbinary' => [$type.'('.($maxLength === -1 ? 'max' : $maxLength).')', $maxLength === -1 ? null : $maxLength, null, null],
            'nchar', 'nvarchar' => [$type.'('.($maxLength === -1 ? 'max' : intdiv($maxLength, 2)).')', $maxLength === -1 ? null : intdiv($maxLength, 2), null, null],
            'decimal', 'numeric' => [$type.'('.$precision.','.$scale.')', null, $precision, $scale],
            'datetime2', 'time', 'datetimeoffset' => [$type.'('.$scale.')', null, null, $scale],
            default => [$type, null, null, null],
        };
    }

    private function databaseOf(TableReference $table): string
    {
        return $this->quoteIdentifier($table->database ?? $this->currentDatabase);
    }

    /**
     * @param  array<string, mixed>  $row  definition and has_module of sys.sql_modules.
     */
    private function moduleText(array $row): ?string
    {
        if (is_string($row['definition'])) {
            return $row['definition'];
        }

        // A module whose text is hidden WITH ENCRYPTION has a NULL definition.
        return (int) $row['has_module'] === 1 ? '-- The definition is encrypted.' : null;
    }

    /**
     * @throws ConnectionFailedException
     */
    private function dsnValue(string $value): string
    {
        if (preg_match('/[;{}\x00-\x1F]/', $value) === 1 && ! str_starts_with($value, '{')) {
            throw new ConnectionFailedException('A connection setting contains characters that are not allowed.');
        }

        return $value;
    }
}
