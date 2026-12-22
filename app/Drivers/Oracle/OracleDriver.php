<?php

declare(strict_types=1);

namespace App\Drivers\Oracle;

use App\Contracts\Database\ServerMonitorInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\ConnectionTestResult;
use App\Data\Database\DriverCapabilities;
use App\Data\Database\Metadata\ColumnInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\BinaryValue;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\QueryResult;
use App\Data\Database\Records\DataColumn;
use App\Drivers\Pdo\AbstractPdoDriver;
use App\Enums\DatabaseType;
use App\Enums\DriverFeature;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\DatabaseConnectionException;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\UnsupportedFeatureException;
use Closure;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Oracle Database through PDO_OCI (Phase 8C, core only).
 *
 * Built without an Oracle server to test against: everything that can be decided
 * without one lives in pure helpers with unit tests (OracleConnectDescriptor,
 * OracleErrorClassifier, OracleStatementKind, OracleValues, OracleSql); the rest is
 * covered by tests/Integration/Drivers/OracleDriverTest, which runs once a server is
 * configured.
 *
 * Oracle's commit model is kept (the user's choice): autocommit is off, so a change in
 * the SQL editor stays pending until a COMMIT in the same run; whatever a run leaves
 * open is rolled back by QueryExecutionService and reported. DDL commits on its own.
 */
class OracleDriver extends AbstractPdoDriver implements ServerMonitorInterface
{
    use OracleClosedFeatures;
    use OracleMetadata;
    use OracleServerMonitor;

    public const OPEN_TRANSACTION_SQL = 'SELECT DBMS_TRANSACTION.LOCAL_TRANSACTION_ID AS LOCAL_TRANSACTION_ID FROM dual';

    public const DDL_COMMITTED_NOTE = 'Oracle committed the earlier changes when it ran the DDL statement.';

    private const MIN_VERSION = '12.2';

    /** ORA codes that mean the session is gone. */
    private const CONNECTION_LOST = [28, 1012, 2396, 3113, 3114, 3135, 12537, 12547];

    private const COMPILE_ERROR_LIMIT = 20;

    protected string $currentSchema = '';

    protected string $serviceName = '';

    private ?int $sessionSid = null;

    private ?int $sessionSerial = null;

    private bool $canCancel = false;

    /** Whether beginStatement() opened a read-only transaction that endStatement() ends. */
    private bool $readOnlyWrapped = false;

    /** @var array<string, array<string, string>> Column types by table, for written values. */
    private array $rowChangeTypes = [];

    public function type(): DatabaseType
    {
        return DatabaseType::Oracle;
    }

    public function capabilities(): DriverCapabilities
    {
        return new DriverCapabilities([
            DriverFeature::Schemas,
            DriverFeature::Transactions,
            DriverFeature::Savepoints,
            DriverFeature::RecordEditing,
            DriverFeature::StoredProcedures,
            DriverFeature::StoredFunctions,
            DriverFeature::Triggers,
            DriverFeature::MaterializedViews,
            DriverFeature::ServerMonitoring,
            ...($this->canCancel ? [DriverFeature::QueryCancellation] : []),
        ], 128);
    }

    /**
     * @throws ConnectionFailedException When the server is older than Oracle 12.2.
     */
    public static function ensureVersion(string $version): void
    {
        if (version_compare($version, self::MIN_VERSION, '<')) {
            throw new ConnectionFailedException('Oracle 12.2 or later is required.');
        }
    }

    public function disconnect(): void
    {
        parent::disconnect();
        $this->readOnlyWrapped = false;
        $this->canCancel = false;
        $this->sessionSid = $this->sessionSerial = null;
        $this->rowChangeTypes = [];
    }

    public function ping(): bool
    {
        if ($this->pdo === null) {
            return false;
        }

        try {
            $this->firstRow('SELECT 1 FROM dual', $this->pdo);

            return true;
        } catch (PDOException) {
            return false;
        }
    }

    public function testConnection(): ConnectionTestResult
    {
        $this->pdo();

        try {
            $this->firstRow('SELECT 1 FROM dual');
        } catch (PDOException $exception) {
            throw $this->classifyConnectError($exception);
        }

        return ConnectionTestResult::succeeded($this->serverVersion(), $this->isEncrypted());
    }

    public function executeQuery(string $sql, array $bindings = [], ?QueryOptions $options = null): QueryResult
    {
        $options ??= new QueryOptions(timeoutSeconds: $this->config->queryTimeoutSeconds ?? 30);

        if ($options->readOnly && ($refusal = OracleStatementKind::readOnlyRefusal($sql)) !== null) {
            throw new QueryExecutionException($refusal);
        }

        $ddl = ! $options->readOnly && OracleStatementKind::of($sql) === 'ddl';
        $unit = $ddl ? OracleStatementKind::createdUnit($sql) : null;
        // Oracle commits pending changes before any DDL, even one that then fails.
        $openBefore = $ddl && $this->inTransaction();

        try {
            $result = $this->runStatement($sql, $bindings, $options);
        } catch (QueryExecutionException $exception) {
            // ORA-24344: created, but with compilation errors (pdo_oci reports it as an error).
            if ($unit !== null && OracleErrorClassifier::oraCode($exception->getMessage()) === 24344) {
                $exception = $this->compileFailure($unit, $exception) ?? $exception;
            }

            throw $this->committedByDdl($openBefore) ? self::withNote($exception) : $exception;
        }

        $failure = $unit !== null ? $this->compileFailure($unit) : null;

        if ($failure !== null) {
            throw $this->committedByDdl($openBefore) ? self::withNote($failure) : $failure;
        }

        return $this->committedByDdl($openBefore) ? self::withMessage($result, self::DDL_COMMITTED_NOTE) : $result;
    }

    /**
     * The statement itself, through the shared PDO path (a seam for tests).
     *
     * @param  array<int|string, scalar|null>  $bindings
     */
    protected function runStatement(string $sql, array $bindings, QueryOptions $options): QueryResult
    {
        return parent::executeQuery($sql, $bindings, $options);
    }

    /**
     * Whether a DDL statement committed a transaction that was open before it.
     */
    private function committedByDdl(bool $openBefore): bool
    {
        if (! $openBefore) {
            return false;
        }

        try {
            return ! $this->inTransaction();
        } catch (DatabaseDriverException) {
            // The note is advice: a failed check leaves it out rather than failing the run.
            return false;
        }
    }

    /**
     * A plain failure gets the note in its message; a timeout or lost connection keeps its
     * own type (the run reports those separately).
     */
    private static function withNote(QueryExecutionException $exception): QueryExecutionException
    {
        if ($exception::class !== QueryExecutionException::class) {
            return $exception;
        }

        return new QueryExecutionException(
            $exception->getMessage()."\n".self::DDL_COMMITTED_NOTE,
            $exception->sqlState,
            $exception->engineCode,
            $exception->position,
            $exception,
        );
    }

    public function inTransaction(): bool
    {
        $row = $this->select(self::OPEN_TRANSACTION_SQL)[0] ?? [];

        return ($row['LOCAL_TRANSACTION_ID'] ?? null) !== null;
    }

    /**
     * Oracle opens a transaction with the first change: nothing to send.
     */
    public function beginTransaction(): void
    {
        $this->pdo();
    }

    /**
     * "sid,serial#" of this session, when this login may cancel statements.
     */
    public function sessionId(): ?string
    {
        return $this->canCancel && $this->sessionSid !== null && $this->sessionSerial !== null
            ? $this->sessionSid.','.$this->sessionSerial
            : null;
    }

    /**
     * Runs on a second connection of the same login: ALTER SYSTEM CANCEL SQL (Oracle 18c+,
     * the ALTER SYSTEM privilege) stops the statement and keeps the session.
     */
    public function cancelSession(string $sessionId): bool
    {
        if (! $this->canCancel) {
            throw UnsupportedFeatureException::feature($this->type(), DriverFeature::QueryCancellation);
        }

        if (preg_match('/^(\d{1,10}),(\d{1,10})$/', $sessionId, $parts) !== 1) {
            throw new QueryExecutionException('Invalid session id.');
        }

        try {
            $this->pdo()->exec(sprintf("ALTER SYSTEM CANCEL SQL '%d, %d'", (int) $parts[1], (int) $parts[2]));

            return true;
        } catch (PDOException $exception) {
            // ORA-00030: the session no longer exists.
            if (OracleErrorClassifier::oraCode($exception->getMessage()) === 30) {
                return false;
            }

            throw $this->classifyStatementError($exception, null);
        }
    }

    public function columnReadOnlyReason(string $dataType, bool $autoIncrement): ?string
    {
        return OracleValues::readOnlyReason($dataType, $autoIncrement);
    }

    public function valueProblem(DataColumn $column, string $value): ?string
    {
        return OracleValues::emptyStringProblem($column, $value);
    }

    protected function createPdo(ConnectionConfig $config): PDO
    {
        $name = (string) $config->database;

        if ($name === '') {
            throw new ConnectionFailedException('An Oracle connection needs a service name or SID.');
        }

        $host = (string) $config->connectHost();
        $port = $config->connectPort() ?? 1521;

        try {
            $descriptor = OracleConnectDescriptor::build($host, $port, $name, ($config->options['oracle_connect_by'] ?? null) === 'sid', $config->connectTimeoutSeconds);
        } catch (InvalidArgumentException $exception) {
            throw new ConnectionFailedException($exception->getMessage());
        }

        $this->ensureReachable($host, $port, $config->connectTimeoutSeconds);

        return new PDO(OracleConnectDescriptor::dsn($descriptor), $config->username, $config->password(), [
            // Oracle's own commit model: changes wait for COMMIT (spec §4).
            PDO::ATTR_AUTOCOMMIT => false,
        ]);
    }

    protected function afterConnect(ConnectionConfig $config): void
    {
        $pdo = $this->pdo();
        $pdo->exec(OracleValues::SESSION_NLS);

        try {
            $version = $this->firstRow("SELECT version_full FROM product_component_version WHERE product LIKE 'Oracle%'")[0] ?? null;
        } catch (PDOException) {
            // version_full exists from 18c on.
            $version = $this->firstRow("SELECT version FROM product_component_version WHERE product LIKE 'Oracle%'")[0] ?? null;
        }

        $version = is_string($version) ? $version : '0';
        self::ensureVersion($version);
        $this->serverVersion = 'Oracle Database '.$version;

        $row = $this->firstRow("SELECT SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA'), SYS_CONTEXT('USERENV', 'SERVICE_NAME'), SYS_CONTEXT('USERENV', 'SID') FROM dual") ?? [];
        $this->currentSchema = is_string($row[0] ?? null) ? $row[0] : (string) $config->username;
        $this->serviceName = is_string($row[1] ?? null) ? $row[1] : (string) $config->database;
        $this->sessionSid = is_numeric($row[2] ?? null) ? (int) $row[2] : null;
        $this->canCancel = false;

        if (version_compare($version, '18', '>=') && $this->sessionSid !== null) {
            try {
                $serial = $this->firstRow('SELECT serial# FROM v$session WHERE sid = '.$this->sessionSid)[0] ?? null;
                $privilege = $this->firstRow("SELECT COUNT(*) FROM session_privs WHERE privilege = 'ALTER SYSTEM'")[0] ?? 0;
                $this->sessionSerial = is_numeric($serial) ? (int) $serial : null;
                $this->canCancel = $this->sessionSerial !== null && (int) $privilege > 0;
            } catch (PDOException) {
                // V$SESSION is not readable for this login: cancel is not offered.
            }
        }

        // Reading the session set nothing to commit; leave no transaction open.
        $pdo->exec('ROLLBACK');
    }

    protected function classifyConnectError(PDOException $exception): DatabaseConnectionException
    {
        return OracleErrorClassifier::connectException($exception);
    }

    /**
     * No TLS on Oracle in this phase (TCPS needs a wallet): the SSH tunnel is the
     * encrypted path.
     */
    protected function isEncrypted(): bool
    {
        return false;
    }

    protected function beginStatement(QueryOptions $options): void
    {
        $pdo = $this->pdo();

        if (defined('PDO::OCI_ATTR_CALL_TIMEOUT')) {
            $pdo->setAttribute((int) constant('PDO::OCI_ATTR_CALL_TIMEOUT'), max(1, $options->timeoutSeconds) * 1000);
        }

        // A read-only transaction must be the first statement of its transaction; inside
        // one already open (the record editor's), the SELECT-only guard still applies.
        if ($options->readOnly && ! $this->inTransaction()) {
            $pdo->exec('SET TRANSACTION READ ONLY');
            $this->readOnlyWrapped = true;
        }
    }

    protected function endStatement(QueryOptions $options, bool $succeeded): void
    {
        if ($this->readOnlyWrapped) {
            $this->readOnlyWrapped = false;
            $this->pdo()->exec('ROLLBACK');
        }
    }

    protected function isTimeout(PDOException $exception): bool
    {
        // ORA-03156: the OCI call timed out (call timeout).
        return self::exceptionCode($exception) === 3156;
    }

    protected function isConnectionLost(PDOException $exception): bool
    {
        return in_array(self::exceptionCode($exception), self::CONNECTION_LOST, true);
    }

    protected function qualifiedTableName(TableReference $table): string
    {
        return OracleSql::qualified($table, $this->currentSchema, $this->quoteIdentifier(...));
    }

    protected function pagedSql(string $query, string $order, int $limit, int $offset): array
    {
        return OracleSql::paged($query, $order, $limit, $offset);
    }

    protected function selectExpression(ColumnInfo $column): string
    {
        return OracleSql::selected($this->quoteIdentifier($column->name), $column->dataType);
    }

    protected function comparedColumn(string $name, string $type): string
    {
        return OracleSql::compared($this->quoteIdentifier($name), $type);
    }

    protected function textExpression(string $quotedColumn): string
    {
        return OracleSql::text($quotedColumn);
    }

    protected function likeCondition(string $textExpression, bool $negate = false): string
    {
        return OracleSql::like($textExpression, $negate);
    }

    protected function emptyCondition(string $textExpression, bool $negate): string
    {
        return OracleSql::emptyCondition($textExpression, $negate);
    }

    /**
     * Oracle has no DEFAULT VALUES, and INSERT … VALUES (DEFAULT) fits one column only.
     */
    protected function insertDefaultsSql(string $qualifiedTable): string
    {
        throw new QueryExecutionException('Oracle needs at least one value to insert a row.');
    }

    /**
     * LOB streams are read here (bounded) before the shared conversion.
     */
    protected function convertFetchedRow(array $row, array $nativeTypes): array
    {
        foreach ($row as $index => $value) {
            if (is_resource($value)) {
                $row[$index] = OracleSql::lob($value, $nativeTypes[$index] ?? null);
            }
        }

        $converted = [];

        foreach ($row as $index => $value) {
            $converted[] = $value instanceof BinaryValue ? $value : $this->values->convert($value, $nativeTypes[$index] ?? null);
        }

        return $converted;
    }

    protected function literal(bool|int|float|string|null $value): string
    {
        return OracleValues::literal($value);
    }

    /**
     * Dates and timestamps are written through the session's masks (TO_DATE…).
     */
    protected function rowChangeValue(TableReference $table, string $column, bool|int|float|string|null $value, Closure $param): string
    {
        $types = $this->rowChangeTypes[$table->schema.'.'.$table->name] ??= array_column(
            array_map(static fn (ColumnInfo $info): array => ['name' => $info->name, 'type' => $info->dataType], $this->getColumns($table)),
            'type',
            'name',
        );

        return $value === null ? $param($value) : OracleValues::writeExpression($types[$column] ?? '', $param($value));
    }

    /**
     * pdo_oci prefixes the OCI call and appends its source file: only Oracle's text stays.
     */
    protected function engineMessage(PDOException $exception): string
    {
        $message = parent::engineMessage($exception);
        $message = (string) preg_replace(['/^(?:OCI[A-Za-z]+:\s*)+/', '/\s*\(ext[\\\\\/]pdo_oci[\\\\\/][^)]*\)\s*$/'], '', $message);

        return trim($message) !== '' ? trim($message) : 'The database server returned an error.';
    }

    /**
     * The errors Oracle recorded for a unit just created, as one failure; null when it
     * compiled cleanly.
     *
     * @param  array{type: string, schema: string|null, name: string}  $unit
     */
    private function compileFailure(array $unit, ?QueryExecutionException $previous = null): ?QueryExecutionException
    {
        $rows = $this->select(
            'SELECT line, position, text FROM all_errors WHERE owner = ? AND name = ? AND type = ? ORDER BY sequence FETCH FIRST '.self::COMPILE_ERROR_LIMIT.' ROWS ONLY',
            [$unit['schema'] ?? $this->currentSchema, $unit['name'], $unit['type']],
        );

        if ($rows === []) {
            return $previous;
        }

        $lines = array_map(
            static fn (array $row): string => sprintf('%s:%s %s', $row['LINE'] ?? '?', $row['POSITION'] ?? '?', trim((string) ($row['TEXT'] ?? ''))),
            $rows,
        );

        return new QueryExecutionException(
            sprintf("Oracle created %s %s with compilation errors:\n%s", $unit['type'], $unit['name'], implode("\n", $lines)),
            engineCode: '24344',
            previous: $previous,
        );
    }

    private static function withMessage(QueryResult $result, string $message): QueryResult
    {
        return new QueryResult(
            $result->columns,
            $result->rows,
            $result->executionTimeMs,
            $result->affectedRows,
            $result->truncated,
            $result->totalRows,
            [...$result->messages, $message],
            $result->moreResults,
        );
    }

    private static function exceptionCode(PDOException $exception): ?int
    {
        $code = $exception->errorInfo[1] ?? null;

        return is_numeric($code) && (int) $code > 0 ? (int) $code : OracleErrorClassifier::oraCode($exception->getMessage());
    }
}
