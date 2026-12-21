<?php

declare(strict_types=1);

namespace App\Drivers\Pdo;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\ObjectEditorInterface;
use App\Contracts\Database\RecordEditorInterface;
use App\Contracts\Database\RowExportInterface;
use App\Contracts\Database\RowImportInterface;
use App\Contracts\Database\SchemaEditorInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\ConnectionTestResult;
use App\Data\Database\Metadata\ColumnInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectApplyResult;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Objects\RoutineParameter;
use App\Data\Database\Objects\RoutineRunResult;
use App\Data\Database\Query\BinaryValue;
use App\Data\Database\Query\FilterCondition;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\QueryResult;
use App\Data\Database\Query\ResultColumn;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Database\Records\BoundStatement;
use App\Data\Database\Records\DataColumn;
use App\Data\Database\Records\RowChange;
use App\Data\Database\Schema\SchemaApplyResult;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Enums\DriverFeature;
use App\Enums\FilterOperator;
use App\Enums\RowChangeType;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\ConnectionTimeoutException;
use App\Exceptions\Database\DatabaseConnectionException;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\NotConnectedException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\QueryTimeoutException;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Exceptions\Database\UnsupportedFeatureException;
use Closure;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * Shared plumbing for PDO-based drivers (MySQL, MariaDB, PostgreSQL, SQLite).
 *
 * It owns the PDO handle, statement execution with row limits, value conversion and
 * error translation. Everything engine-specific — DSN, session setup, timeouts,
 * read-only enforcement, catalogue queries, error classification, identifier quoting —
 * is implemented by the concrete driver. Adding a new PDO engine means writing one
 * subclass; existing drivers are not touched.
 */
abstract class AbstractPdoDriver implements DatabaseDriverInterface, ObjectEditorInterface, RecordEditorInterface, RowExportInterface, RowImportInterface, SchemaEditorInterface
{
    use PdoRowExport;
    use PdoRowImport;

    protected ?PDO $pdo = null;

    protected ?ConnectionConfig $config = null;

    protected ?string $serverVersion = null;

    public function __construct(protected readonly PdoValueConverter $values = new PdoValueConverter) {}

    /**
     * Open the PDO connection. Implementations must apply connect timeouts and SSL.
     *
     * @throws PDOException
     * @throws DatabaseDriverException
     */
    abstract protected function createPdo(ConnectionConfig $config): PDO;

    /**
     * Map a PDOException raised while connecting to the right connection exception.
     */
    abstract protected function classifyConnectError(PDOException $exception): DatabaseConnectionException;

    /**
     * Run engine session setup after connecting (time zone, encoding, server flavour…).
     *
     * @throws PDOException
     */
    protected function afterConnect(ConnectionConfig $config): void {}

    /**
     * Whether the current connection is encrypted (TLS), as reported by the server.
     */
    abstract protected function isEncrypted(): bool;

    /**
     * Apply statement timeout and read-only mode before a user statement.
     *
     * @throws PDOException
     * @throws DatabaseDriverException
     */
    abstract protected function beginStatement(QueryOptions $options): void;

    /**
     * Undo what beginStatement() changed. Must not throw on a healthy connection.
     *
     * @param  bool  $succeeded  Whether the statement executed without error.
     */
    abstract protected function endStatement(QueryOptions $options, bool $succeeded): void;

    /**
     * Whether a PDOException raised by a statement means its timeout was hit.
     */
    abstract protected function isTimeout(PDOException $exception): bool;

    /**
     * Whether a PDOException means the connection itself is gone.
     */
    abstract protected function isConnectionLost(PDOException $exception): bool;

    /**
     * Fully qualified, quoted table name for SQL in this engine.
     */
    abstract protected function qualifiedTableName(TableReference $table): string;

    public function connect(ConnectionConfig $config): void
    {
        $this->disconnect();

        try {
            $pdo = $this->createPdo($config);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
            $this->pdo = $pdo;
            $this->config = $config;
            $this->afterConnect($config);
        } catch (PDOException $exception) {
            $this->disconnect();

            throw $this->classifyConnectError($exception);
        } catch (Throwable $exception) {
            $this->disconnect();

            throw $exception;
        }
    }

    public function disconnect(): void
    {
        // Dropping the last reference closes the PDO connection.
        $this->pdo = null;
        $this->config = null;
        $this->serverVersion = null;
    }

    public function isConnected(): bool
    {
        return $this->pdo !== null;
    }

    public function ping(): bool
    {
        if ($this->pdo === null) {
            return false;
        }

        try {
            $this->firstRow('SELECT 1', $this->pdo);

            return true;
        } catch (PDOException) {
            return false;
        }
    }

    public function testConnection(): ConnectionTestResult
    {
        $this->pdo();

        try {
            $this->firstRow('SELECT 1');
        } catch (PDOException $exception) {
            throw $this->classifyConnectError($exception);
        }

        return ConnectionTestResult::succeeded($this->serverVersion(), $this->isEncrypted());
    }

    public function serverVersion(): ?string
    {
        $this->pdo();

        return $this->serverVersion;
    }

    public function executeQuery(string $sql, array $bindings = [], ?QueryOptions $options = null): QueryResult
    {
        $options ??= new QueryOptions(timeoutSeconds: $this->config->queryTimeoutSeconds ?? 30);
        $pdo = $this->pdo();
        $started = hrtime(true);
        $succeeded = false;

        try {
            $this->beginStatement($options);
            $statement = $pdo->prepare($sql);
            $this->bind($statement, $bindings);
            $statement->execute();
            $result = $this->readResult($statement, $options, $started);
            $succeeded = true;

            return $result;
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, $options);
        } finally {
            $this->safelyEndStatement($options, $succeeded);
        }
    }

    /**
     * pdo_mysql and pdo_pgsql report the server's transaction status here, so a
     * transaction started by a user's BEGIN statement counts. SqliteDriver overrides it.
     */
    public function inTransaction(): bool
    {
        return $this->pdo()->inTransaction();
    }

    public function rollBackTransaction(): void
    {
        if ($this->pdo === null) {
            return;
        }

        try {
            if ($this->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }
        } catch (DatabaseDriverException|PDOException) {
            $this->disconnect();
        }
    }

    public function sessionId(): ?string
    {
        return null;
    }

    public function cancelSession(string $sessionId): bool
    {
        throw UnsupportedFeatureException::feature($this->type(), DriverFeature::QueryCancellation);
    }

    public function getTableData(TableReference $table, TableDataRequest $request, ?QueryOptions $options = null): QueryResult
    {
        ['select' => $select, 'where' => $where, 'order' => $order, 'bindings' => $bindings] = $this->tableSelect($table, $request, $this->getColumns($table));

        // One row more than the page: "truncated" then means there is a next page.
        [$sql, $pageBindings] = $this->pagedSql($select.$where, $order, $request->perPage + 1, $request->offset());

        $options ??= new QueryOptions(maxRows: $request->perPage, timeoutSeconds: $this->config->queryTimeoutSeconds ?? 30);
        $page = $this->executeQuery($sql, [...$bindings, ...$pageBindings], new QueryOptions(
            maxRows: min($request->perPage, $options->maxRows),
            timeoutSeconds: $options->timeoutSeconds,
            readOnly: $options->readOnly,
        ));

        if (! $request->withTotal) {
            return $page;
        }

        $count = $this->executeQuery('SELECT COUNT(*) FROM '.$this->qualifiedTableName($table).$where, $bindings, new QueryOptions(1, $options->timeoutSeconds, $options->readOnly));

        return new QueryResult(
            $page->columns,
            $page->rows,
            $page->executionTimeMs + $count->executionTimeMs,
            $page->affectedRows,
            $page->truncated,
            is_numeric($count->rows[0][0] ?? null) ? (int) $count->rows[0][0] : null,
            $page->messages,
        );
    }

    /**
     * Enforce the connect timeout for the TCP handshake ourselves before handing over to the
     * client library.
     *
     * libpq does not honour connect_timeout on every platform (the libpq 11 bundled with the
     * Windows PHP builds waits for the OS TCP timeout, ~21 s, on a host that drops packets), and
     * the ODBC driver of SQL Server retries a refused port for several seconds. A bounded probe
     * to the same (policy-checked) address makes the timeout reliable everywhere; once the port
     * answers, the library's own handshake follows. Unix-socket hosts are not probed.
     *
     * @throws ConnectionTimeoutException when nothing answers within the timeout
     * @throws ConnectionFailedException when the connection is refused or the host cannot be resolved
     */
    protected function ensureReachable(string $host, int $port, int $timeoutSeconds): void
    {
        if ($host === '' || str_starts_with($host, '/')) {
            return;
        }

        $address = str_contains($host, ':') ? '['.trim($host, '[]').']' : $host;
        $errno = 0;
        $error = '';
        $socket = @stream_socket_client(
            sprintf('tcp://%s:%d', $address, $port),
            $errno,
            $error,
            (float) max(1, $timeoutSeconds),
        );

        $error = (string) $error;

        if (is_resource($socket)) {
            fclose($socket);

            return;
        }

        // 10060 = WSAETIMEDOUT, 110 / 60 = ETIMEDOUT on Linux / BSD.
        if (in_array($errno, [10060, 110, 60], true) || str_contains(strtolower($error), 'timed out')) {
            throw new ConnectionTimeoutException('The database server did not respond before the connection timeout.');
        }

        throw new ConnectionFailedException(sprintf(
            'Could not connect to the server on port %d: %s',
            $port,
            $error !== '' ? trim($error) : 'connection failed',
        ));
    }

    /**
     * How a column is read in the data tab: by name, unless the engine shows the type as
     * text (the expression then keeps the column's name).
     */
    protected function selectExpression(ColumnInfo $column): string
    {
        return $this->quoteIdentifier($column->name);
    }

    /**
     * A page of a SELECT: the SQL with its ORDER BY ('' when unsorted) and the bound
     * values of the page, after those of the query.
     *
     * @return array{string, list<int>}
     */
    protected function pagedSql(string $query, string $order, int $limit, int $offset): array
    {
        return [$query.$order.' LIMIT ? OFFSET ?', [$limit, $offset]];
    }

    /**
     * The parts of the SELECT for a table request, without its page.
     *
     * @param  list<ColumnInfo>  $columns  Every column of the table.
     * @return array{select: string, where: string, order: string, bindings: list<scalar|null>}
     *
     * @throws QueryExecutionException
     */
    private function tableSelect(TableReference $table, TableDataRequest $request, array $columns): array
    {
        if ($columns === []) {
            throw new QueryExecutionException(sprintf('Table "%s" does not exist or has no columns.', $table->displayName()));
        }

        $names = array_map(static fn (ColumnInfo $column): string => $column->name, $columns);
        $byName = array_combine($names, $columns);
        $selected = $request->columns ?? $names;
        $filtered = array_map(static fn (FilterCondition $condition): string => $condition->column, $request->filter->conditions ?? []);
        $this->assertKnownColumns([...$selected, ...array_map(static fn ($sort) => $sort->column, $request->orderBy), ...$filtered], $names);

        $bindings = [];
        $where = $this->whereClause($request, array_column($columns, 'dataType', 'name'), $bindings);

        return [
            'select' => 'SELECT '.implode(', ', array_map(fn (string $name): string => $this->selectExpression($byName[$name]), $selected)).' FROM '.$this->qualifiedTableName($table),
            'where' => $where,
            'order' => $request->orderBy === [] ? '' : ' ORDER BY '.implode(', ', array_map(
                fn ($sort): string => $this->quoteIdentifier($sort->column).' '.$sort->direction->sql(),
                $request->orderBy,
            )),
            'bindings' => $bindings,
        ];
    }

    /**
     * @param  list<string>  $names
     * @param  list<string>  $columns
     *
     * @throws QueryExecutionException
     */
    protected function assertKnownColumns(array $names, array $columns): void
    {
        foreach ($names as $name) {
            if (! in_array($name, $columns, true)) {
                throw new QueryExecutionException(sprintf('Unknown column "%s".', $name));
            }
        }
    }

    public function rowChangeStatement(TableReference $table, RowChange $change): BoundStatement
    {
        $bindings = [];
        $sql = $this->buildRowChange($table, $change, static function (bool|int|float|string|null $value) use (&$bindings): string {
            $bindings[] = $value;

            return '?';
        });

        return new BoundStatement($sql, $bindings);
    }

    public function rowChangePreview(TableReference $table, RowChange $change): string
    {
        return $this->buildRowChange($table, $change, $this->literal(...)).';';
    }

    public function columnReadOnlyReason(string $dataType, bool $autoIncrement): ?string
    {
        return null;
    }

    public function valueProblem(DataColumn $column, string $value): ?string
    {
        return null;
    }

    public function countRowsWithKey(TableReference $table, array $key, QueryOptions $options): int
    {
        $bindings = [];
        $where = $this->keyCondition($table, $key, static function (bool|int|float|string|null $value) use (&$bindings): string {
            $bindings[] = $value;

            return '?';
        });
        $result = $this->executeQuery('SELECT COUNT(*) FROM '.$this->qualifiedTableName($table).' WHERE '.$where, $bindings, new QueryOptions(1, $options->timeoutSeconds, $options->readOnly));
        $count = $result->rows[0][0] ?? null;

        return is_numeric($count) ? (int) $count : 0;
    }

    public function beginTransaction(): void
    {
        try {
            $this->pdo()->exec($this->beginTransactionSql());
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }
    }

    public function commitTransaction(): void
    {
        try {
            $this->pdo()->exec('COMMIT');
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }
    }

    /**
     * Run a table designer plan (SchemaEditorInterface).
     *
     * - Engines with transactional DDL run the plan in one transaction: a failure rolls
     *   everything back and nothing is reported as applied.
     * - Otherwise (MySQL, MariaDB: each DDL statement commits) the statements run in
     *   order and stop at the first failure; `applied` lists those that took effect.
     * - Statements the engine ignores inside a transaction (SQLite's PRAGMA lines) run
     *   before and after it; the closing ones run even when the plan fails.
     */
    public function applySchemaPlan(SchemaChangePlan $plan, QueryOptions $options): SchemaApplyResult
    {
        $started = hrtime(true);
        $elapsed = static fn (): float => (hrtime(true) - $started) / 1e6;
        $statements = $plan->statements;
        $prefix = [];
        $suffix = [];

        while ($statements !== [] && $this->runsOutsideTransaction($statements[0])) {
            $prefix[] = array_shift($statements);
        }

        while ($statements !== [] && $this->runsOutsideTransaction($statements[count($statements) - 1])) {
            array_unshift($suffix, array_pop($statements));
        }

        $offset = count($prefix);
        $transactional = $this->schemaDdlIsTransactional() && $plan->atomic;
        $applied = [];

        try {
            foreach ($prefix as $statement) {
                $this->executeQuery($statement, [], $options);
            }

            if ($transactional) {
                $this->pdo()->exec($this->beginTransactionSql());
            }

            foreach ($statements as $index => $statement) {
                try {
                    $problem = $this->schemaStatementProblem($statement, $this->executeQuery($statement, [], $options));
                } catch (QueryExecutionException $exception) {
                    if ($transactional) {
                        $this->rollBackTransaction();
                    }

                    return new SchemaApplyResult(false, $transactional ? [] : $applied, $offset + $index, $exception->errorCode(), $exception->getMessage(), $elapsed());
                }

                if ($problem !== null) {
                    if ($transactional) {
                        $this->rollBackTransaction();
                    }

                    return new SchemaApplyResult(false, $transactional ? [] : $applied, $offset + $index, 'schema_check_failed', $problem, $elapsed());
                }

                $applied[] = $statement;
            }

            if ($transactional) {
                $this->pdo()->exec('COMMIT');
            }
        } catch (Throwable $exception) {
            // Lost connection, failed COMMIT, a bug…: nothing may stay half-applied.
            try {
                $this->rollBackTransaction();
            } catch (Throwable) {
                // The original error is the one to report.
            }

            throw $exception instanceof PDOException ? $this->classifyStatementError($exception, $options) : $exception;
        } finally {
            foreach ($suffix as $statement) {
                try {
                    $this->executeQuery($statement, [], $options);
                } catch (Throwable) {
                    // Restoring session settings must not hide the outcome.
                }
            }
        }

        return new SchemaApplyResult(true, [...$prefix, ...$applied, ...$suffix], timeMs: $elapsed());
    }

    /**
     * Runs an object save plan (Phase 6B). Where DDL is transactional and the plan is
     * atomic, everything runs in one transaction that is committed only when the target
     * object exists afterwards. Otherwise (MySQL) statements run one by one: a failure
     * after the DROP of the original runs the plan's restore statements, a failure while
     * a temporary copy exists runs its cleanup statements.
     */
    public function applyObjectPlan(ObjectSavePlan $plan, ObjectReference $target, QueryOptions $options): ObjectApplyResult
    {
        $started = hrtime(true);
        $transactional = $this->objectDdlIsTransactional() && $plan->atomic;
        $config = $this->config;
        $applied = [];

        try {
            if ($transactional) {
                $this->pdo()->exec($this->beginTransactionSql());
                $this->afterObjectTransactionBegin();
            }

            $before = $this->routineVersions($target);

            foreach ($plan->statements as $index => $statement) {
                try {
                    $this->runObjectStatement($statement, $options);
                } catch (QueryExecutionException $exception) {
                    return $this->objectPlanFailed($plan, $target, $config, $transactional, $applied, $index, $exception->errorCode(), $exception->getMessage(), $options, $started);
                } catch (NotConnectedException $exception) {
                    if ($transactional || $plan->dropIndex === null || $index < $plan->dropIndex) {
                        throw $exception;
                    }

                    // The statement may or may not have run: the catalog tells.
                    $exists = $this->reopenForObjectPlan($config, $plan, $target) && $this->objectExists($target);

                    if (! $exists) {
                        return $this->objectPlanFailed($plan, $target, $config, false, $applied, $index, $exception->errorCode(), $exception->getMessage(), $options, $started, true);
                    }

                    if ($index === $plan->dropIndex) {
                        return new ObjectApplyResult(false, $applied, $index, $exception->errorCode(), $exception->getMessage(), timeMs: $this->elapsedMs($started));
                    }
                }

                $applied[] = $statement;
            }

            $after = $this->routineVersions($target);

            // CREATE OR REPLACE with another overload's arguments replaced that one.
            if ($plan->dropOldOverload !== null) {
                foreach ($before as $oid => $version) {
                    if ((string) $oid !== $plan->replacedRoutine && ($after[$oid] ?? null) !== $version) {
                        return $this->objectPlanFailed($plan, $target, $config, $transactional, $applied, count($plan->statements) - 1, 'object_exists', sprintf(
                            'Another "%s" with these arguments already exists: nothing was saved.',
                            $target->name,
                        ), $options, $started);
                    }
                }
            }

            // CREATE OR REPLACE with new arguments adds an overload instead of replacing.
            if ($plan->dropOldOverload !== null && count($after) > count($before)) {
                try {
                    $this->runObjectStatement($plan->dropOldOverload, $options);
                } catch (QueryExecutionException $exception) {
                    return $this->objectPlanFailed($plan, $target, $config, $transactional, $applied, count($plan->statements), $exception->errorCode(), $exception->getMessage(), $options, $started);
                }

                $applied[] = $plan->dropOldOverload;
            }

            if (! $this->objectExists($target)) {
                return $this->objectPlanFailed($plan, $target, $config, $transactional, $applied, count($plan->statements), 'wrong_object', sprintf(
                    'After the statements ran there is no %s named "%s": nothing was saved.',
                    str_replace('_', ' ', $target->kind->value),
                    $target->name,
                ), $options, $started);
            }

            if ($transactional) {
                $this->pdo()->exec('COMMIT');
            }
        } catch (Throwable $exception) {
            // Lost connection, failed COMMIT, a bug…: nothing may stay half-applied.
            try {
                $this->rollBackTransaction();
            } catch (Throwable) {
                // The original error is the one to report.
            }

            throw $exception instanceof PDOException ? $this->classifyStatementError($exception, $options) : $exception;
        }

        $saved = array_key_first(array_diff_assoc($after, $before));

        return new ObjectApplyResult(true, $applied, timeMs: $this->elapsedMs($started), routineId: $saved === null ? null : (string) $saved);
    }

    /**
     * Runs one statement of an object plan exactly as written.
     */
    protected function runObjectStatement(string $statement, QueryOptions $options): void
    {
        $this->executeQuery($statement, [], $options);
    }

    /**
     * Prepares a (re)opened session for a plan's statements: its default database and
     * the session variables the object was created with.
     */
    protected function enterObjectSession(ObjectSavePlan $plan, ObjectReference $target): void {}

    private function reopenForObjectPlan(?ConnectionConfig $config, ObjectSavePlan $plan, ObjectReference $target): bool
    {
        if ($config === null) {
            return false;
        }

        try {
            $this->connect($config);
            $this->enterObjectSession($plan, $target);

            return true;
        } catch (DatabaseDriverException) {
            return false;
        }
    }

    /**
     * Runs the original definition again after a failed save: the connection is opened
     * again if it was lost, and the statement gets at least two minutes, because another
     * session may still hold the lock that made the save fail.
     *
     * @return ?bool Null when the object exists after all, so nothing is missing.
     */
    private function restoreObject(ObjectSavePlan $plan, ObjectReference $target, ?ConnectionConfig $config, QueryOptions $options): ?bool
    {
        $patient = new QueryOptions(timeoutSeconds: max(120, $options->timeoutSeconds));

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                if (! $this->isConnected() && ! $this->reopenForObjectPlan($config, $plan, $target)) {
                    continue;
                }

                if ($this->objectExists($target)) {
                    return null;
                }

                foreach ($plan->restore as $statement) {
                    $this->runObjectStatement($statement, $patient);
                }

                return true;
            } catch (NotConnectedException) {
                continue;
            } catch (DatabaseDriverException) {
                return false;
            }
        }

        return false;
    }

    /**
     * Runs maintenance statements one by one, each outside any transaction of ours, and
     * returns the engine's messages (MySQL Msg_type / Msg_text rows), or one line per
     * statement when the engine reports nothing.
     */
    public function runMaintenance(SchemaChangePlan $plan, QueryOptions $options): array
    {
        $messages = [];

        foreach ($plan->statements as $statement) {
            $result = $this->executeQuery($statement, [], $options);
            $names = array_map(static fn (ResultColumn $column): string => strtolower($column->name), $result->columns);
            $type = array_search('msg_type', $names, true);
            $text = array_search('msg_text', $names, true);

            if ($type !== false && $text !== false && $result->rows !== []) {
                foreach ($result->rows as $row) {
                    $cell = static fn (mixed $value): string => is_scalar($value) ? (string) $value : '';
                    $messages[] = sprintf('%s: %s', $cell($row[$type] ?? null), $cell($row[$text] ?? null));
                }

                continue;
            }

            $messages[] = sprintf('%s: done (%.0f ms)', $statement, $result->executionTimeMs);
        }

        return $messages;
    }

    public function routineParameters(ObjectReference $routine): array
    {
        throw new SchemaChangeRejectedException('Running routines is not available for this database engine.', 'unsupported_change');
    }

    public function runRoutine(ObjectReference $routine, array $arguments, QueryOptions $options, int $maxResultSets, int $maxRows): RoutineRunResult
    {
        throw new SchemaChangeRejectedException('Running routines is not available for this database engine.', 'unsupported_change');
    }

    /**
     * @param  list<RoutineParameter>  $parameters
     * @param  list<?string>  $arguments
     *
     * @throws SchemaChangeRejectedException invalid_statement
     */
    protected static function assertRoutineArguments(array $parameters, array $arguments): void
    {
        $expected = count(array_filter($parameters, static fn (RoutineParameter $parameter): bool => $parameter->takesValue()));

        if (count($arguments) !== $expected) {
            throw new SchemaChangeRejectedException(sprintf('The routine takes %d argument(s); %d were given.', $expected, count($arguments)), 'invalid_statement');
        }
    }

    /**
     * An OUT value as text for the run panel (binary as hex).
     */
    protected static function routineValue(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            $value instanceof BinaryValue => '0x'.bin2hex($value->preview).($value->sizeBytes > strlen($value->preview) ? '…' : ''),
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => null,
        };
    }

    abstract public function objectExists(ObjectReference $object): bool;

    /**
     * The routines that carry this name in the object's schema (PostgreSQL overloads):
     * oid => a version that changes whenever the routine is replaced.
     *
     * @return array<int|string, string>
     */
    protected function routineVersions(ObjectReference $routine): array
    {
        return [];
    }

    /**
     * @param  list<string>  $applied
     * @param  bool  $dropped  The original is gone although the statement at $dropIndex reported an error.
     */
    private function objectPlanFailed(ObjectSavePlan $plan, ObjectReference $target, ?ConnectionConfig $config, bool $transactional, array $applied, int $index, string $errorCode, string $message, QueryOptions $options, int $started, bool $dropped = false): ObjectApplyResult
    {
        if ($transactional) {
            $this->rollBackTransaction();

            return new ObjectApplyResult(false, [], $index, $errorCode, $message, timeMs: $this->elapsedMs($started));
        }

        $restored = null;

        if ($plan->dropIndex !== null && ($dropped || $index > $plan->dropIndex) && $plan->restore !== []) {
            $restored = $this->restoreObject($plan, $target, $config, $options);
        } elseif ($index > 0 && ($plan->dropIndex === null || $index < $plan->dropIndex)) {
            foreach ($plan->cleanup as $statement) {
                try {
                    $this->runObjectStatement($statement, $options);
                } catch (DatabaseDriverException) {
                    // Best effort: the original failure is the one to report.
                }
            }
        }

        return new ObjectApplyResult(false, $applied, $index, $errorCode, $message, $restored, $this->elapsedMs($started), original: $restored === false ? implode(";\n", $plan->restore) : null);
    }

    /**
     * Whether DDL can be rolled back in this engine (PostgreSQL, SQLite).
     */
    protected function schemaDdlIsTransactional(): bool
    {
        return true;
    }

    /**
     * Whether an atomic object save (view, routine, trigger) runs in one transaction.
     * The same as table DDL unless the engine says otherwise (CockroachDB: views and
     * routines can be rolled back, table changes cannot).
     */
    protected function objectDdlIsTransactional(): bool
    {
        return $this->schemaDdlIsTransactional();
    }

    /**
     * Session setup right after an object save's BEGIN.
     *
     * @throws PDOException
     */
    protected function afterObjectTransactionBegin(): void {}

    /**
     * Statements of a schema plan to run outside its transaction.
     */
    protected function runsOutsideTransaction(string $statement): bool
    {
        return false;
    }

    /**
     * Why a statement that ran must still fail the plan (null when it is fine).
     */
    protected function schemaStatementProblem(string $statement, QueryResult $result): ?string
    {
        return null;
    }

    /**
     * The statement that opens a transaction in this engine.
     */
    protected function beginTransactionSql(): string
    {
        return 'BEGIN';
    }

    /**
     * An INSERT that gives every column its default.
     */
    protected function insertDefaultsSql(string $qualifiedTable): string
    {
        return 'INSERT INTO '.$qualifiedTable.' DEFAULT VALUES';
    }

    /**
     * A table's column where it is compared with a value of the user.
     *
     * @param  string  $type  The column's type (ColumnInfo::$dataType).
     */
    protected function comparedColumn(string $name, string $type): string
    {
        return $this->quoteIdentifier($name);
    }

    /**
     * The column as text, for "contains" filters and the search (any column type).
     */
    protected function textExpression(string $quotedColumn): string
    {
        return 'CAST('.$quotedColumn.' AS TEXT)';
    }

    /**
     * A LIKE match of a text expression against one bound pattern, case-insensitive
     * where the engine can do it simply. "!" escapes the pattern's wildcards.
     */
    protected function likeCondition(string $textExpression, bool $negate = false): string
    {
        return $textExpression.($negate ? ' NOT LIKE ' : ' LIKE ')."? ESCAPE '!'";
    }

    /**
     * The "is empty" filter ("is not empty" when negated) of a column read as text.
     */
    protected function emptyCondition(string $textExpression, bool $negate): string
    {
        return $textExpression.($negate ? " <> ''" : " = ''");
    }

    /**
     * A value written as an SQL literal of this engine (SQL preview only).
     */
    protected function literal(bool|int|float|string|null $value): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $value ? 'TRUE' : 'FALSE',
            is_int($value) => (string) $value,
            is_float($value) => is_finite($value) ? var_export($value, true) : $this->pdo()->quote((string) $value),
            default => $this->pdo()->quote($value),
        };
    }

    /**
     * WHERE clause for the filter and the search ('' when there is neither), adding
     * their values to $bindings in order.
     *
     * @param  array<array-key, string>  $columns  The types of every column of the table, by name (the search looks in all of them).
     * @param  list<scalar|null>  $bindings
     */
    private function whereClause(TableDataRequest $request, array $columns, array &$bindings): string
    {
        $parts = [];

        if ($request->filter !== null && ! $request->filter->isEmpty()) {
            $conditions = [];

            foreach ($request->filter->conditions as $condition) {
                $conditions[] = $this->filterCondition($condition, $columns[$condition->column] ?? '', $bindings);
            }

            $parts[] = '('.implode($request->filter->matchAll ? ' AND ' : ' OR ', $conditions).')';
        }

        $search = $request->searchText();

        if ($search !== null) {
            $matches = [];

            foreach ($columns as $column => $type) {
                $matches[] = $this->likeCondition($this->textExpression($this->comparedColumn((string) $column, $type)));
                $bindings[] = '%'.self::escapeLike($search).'%';
            }

            $parts[] = '('.implode(' OR ', $matches).')';
        }

        return $parts === [] ? '' : ' WHERE '.implode(' AND ', $parts);
    }

    /**
     * @param  list<scalar|null>  $bindings
     */
    private function filterCondition(FilterCondition $condition, string $type, array &$bindings): string
    {
        $column = $this->comparedColumn($condition->column, $type);
        $value = (string) $condition->value;
        $compare = static function (string $operator) use ($column, $value, &$bindings): string {
            $bindings[] = $value;

            return $column.' '.$operator.' ?';
        };
        $like = function (string $pattern, bool $negate = false) use ($column, &$bindings): string {
            $bindings[] = $pattern;

            return $this->likeCondition($this->textExpression($column), $negate);
        };

        return match ($condition->operator) {
            FilterOperator::Equals => $compare('='),
            FilterOperator::NotEquals => $compare('<>'),
            FilterOperator::LessThan => $compare('<'),
            FilterOperator::LessOrEqual => $compare('<='),
            FilterOperator::GreaterThan => $compare('>'),
            FilterOperator::GreaterOrEqual => $compare('>='),
            FilterOperator::Contains => $like('%'.self::escapeLike($value).'%'),
            FilterOperator::NotContains => $like('%'.self::escapeLike($value).'%', true),
            FilterOperator::StartsWith => $like(self::escapeLike($value).'%'),
            FilterOperator::EndsWith => $like('%'.self::escapeLike($value)),
            FilterOperator::IsNull => $column.' IS NULL',
            FilterOperator::IsNotNull => $column.' IS NOT NULL',
            FilterOperator::IsEmpty => $this->emptyCondition($this->textExpression($column), false),
            FilterOperator::IsNotEmpty => $this->emptyCondition($this->textExpression($column), true),
        };
    }

    /**
     * @param  Closure(bool|int|float|string|null): string  $param  Placeholder (or literal) for a value.
     */
    private function buildRowChange(TableReference $table, RowChange $change, Closure $param): string
    {
        $from = $this->qualifiedTableName($table);

        return match ($change->type) {
            RowChangeType::Insert => $change->values === []
                ? $this->insertDefaultsSql($from)
                : sprintf(
                    'INSERT INTO %s (%s) VALUES (%s)',
                    $from,
                    implode(', ', array_map($this->quoteIdentifier(...), array_keys($change->values))),
                    implode(', ', array_map(fn (string $column, bool|int|float|string|null $value): string => $this->rowChangeValue($table, $column, $value, $param), array_keys($change->values), array_values($change->values))),
                ),
            RowChangeType::Update => sprintf(
                'UPDATE %s SET %s WHERE %s',
                $from,
                implode(', ', array_map(
                    fn (string $column, bool|int|float|string|null $value): string => $this->quoteIdentifier($column).' = '.$this->rowChangeValue($table, $column, $value, $param),
                    array_keys($change->values),
                    array_values($change->values),
                )),
                $this->keyCondition($table, $change->key, $param),
            ),
            RowChangeType::Delete => sprintf('DELETE FROM %s WHERE %s', $from, $this->keyCondition($table, $change->key, $param)),
        };
    }

    /**
     * @param  array<string, scalar|null>  $key
     * @param  Closure(bool|int|float|string|null): string  $param
     */
    private function keyCondition(TableReference $table, array $key, Closure $param): string
    {
        $parts = [];

        foreach ($key as $column => $value) {
            $parts[] = $this->quoteIdentifier((string) $column).($value === null ? ' IS NULL' : ' = '.$this->rowChangeValue($table, (string) $column, $value, $param));
        }

        return implode(' AND ', $parts);
    }

    /**
     * The SQL for one value of a row change or key: the placeholder (or literal) $param
     * gives, which an engine may wrap to read the text the same way for every session
     * (SQL Server: datetime under any DATEFORMAT).
     *
     * @param  Closure(bool|int|float|string|null): string  $param
     *
     * @throws NotConnectedException
     * @throws QueryExecutionException
     */
    protected function rowChangeValue(TableReference $table, string $column, bool|int|float|string|null $value, Closure $param): string
    {
        return $param($value);
    }

    /**
     * Escape LIKE wildcards with "!" (see likeCondition()).
     */
    private static function escapeLike(string $text): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text);
    }

    public function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    /**
     * The open PDO handle.
     *
     * @throws NotConnectedException
     */
    protected function pdo(): PDO
    {
        return $this->pdo ?? throw new NotConnectedException('The database connection is not open.');
    }

    /**
     * Runs a parameterless internal statement and returns its first row (numeric keys),
     * always closing the cursor (required in MySQL's unbuffered mode).
     *
     * @return array<int, mixed>|null
     */
    protected function firstRow(string $sql, ?PDO $pdo = null): ?array
    {
        $statement = ($pdo ?? $this->pdo())->query($sql);

        if ($statement === false) {
            return null;
        }

        try {
            $row = $statement->fetch(PDO::FETCH_NUM);
        } finally {
            $statement->closeCursor();
        }

        return is_array($row) ? $row : null;
    }

    /**
     * Run a catalogue query with bound parameters and return every row (catalogue
     * results are small and bounded by the object being inspected).
     *
     * @param  array<int|string, scalar|null>  $params
     * @return list<array<string, mixed>>
     *
     * @throws DatabaseDriverException
     */
    protected function select(string $sql, array $params = []): array
    {
        try {
            $statement = $this->pdo()->prepare($sql);
            $this->bind($statement, $params);
            $statement->execute();

            /** @var list<array<string, mixed>> $rows */
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            $statement->closeCursor();

            return $rows;
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }
    }

    /**
     * @param  array<int|string, scalar|null>  $bindings
     */
    protected function bind(PDOStatement $statement, array $bindings): void
    {
        foreach ($bindings as $key => $value) {
            $parameter = is_int($key) ? $key + 1 : (str_starts_with($key, ':') ? $key : ':'.$key);
            $type = match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };

            $statement->bindValue($parameter, $value, $type);
        }
    }

    /**
     * Read at most maxRows rows (plus one to detect truncation) without buffering the
     * rest of the result in PHP.
     */
    protected function readResult(PDOStatement $statement, QueryOptions $options, int $startedNs): QueryResult
    {
        $columnCount = $statement->columnCount();

        if ($columnCount === 0) {
            $affected = $statement->rowCount();
            $statement->closeCursor();

            return QueryResult::affected($affected, $this->elapsedMs($startedNs));
        }

        $result = $this->readRowset($statement, $options, $startedNs);
        $statement->closeCursor();

        return $result;
    }

    /**
     * The current rowset of a statement that has columns, at most $options->maxRows rows,
     * leaving the cursor open for nextRowset().
     */
    protected function readRowset(PDOStatement $statement, QueryOptions $options, int $startedNs): QueryResult
    {
        $columns = $this->resultColumns($statement, $statement->columnCount());
        $nativeTypes = array_map(static fn (ResultColumn $column): ?string => $column->nativeType, $columns);
        $rows = [];
        $truncated = false;

        while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
            if (count($rows) >= $options->maxRows) {
                $truncated = true;
                break;
            }

            /** @var list<mixed> $row */
            $rows[] = $this->convertFetchedRow($row, $nativeTypes);
        }

        return new QueryResult($columns, $rows, $this->elapsedMs($startedNs), truncated: $truncated);
    }

    /**
     * A fetched row as cell values.
     *
     * @param  list<mixed>  $row
     * @param  list<string|null>  $nativeTypes
     * @return list<scalar|BinaryValue|null>
     */
    protected function convertFetchedRow(array $row, array $nativeTypes): array
    {
        return $this->values->convertRow($row, $nativeTypes);
    }

    /**
     * @return list<ResultColumn>
     */
    protected function resultColumns(PDOStatement $statement, int $columnCount): array
    {
        $columns = [];

        for ($index = 0; $index < $columnCount; $index++) {
            $meta = $statement->getColumnMeta($index) ?: [];
            $name = is_string($meta['name'] ?? null) ? $meta['name'] : 'column_'.($index + 1);
            $columns[] = new ResultColumn($name, $this->nativeTypeOf($meta));
        }

        return $columns;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    protected function nativeTypeOf(array $meta): ?string
    {
        $type = $meta['native_type'] ?? null;

        return is_string($type) && $type !== '' ? strtolower($type) : null;
    }

    protected function classifyStatementError(PDOException $exception, ?QueryOptions $options): DatabaseDriverException
    {
        if ($this->isTimeout($exception)) {
            $info = $exception->errorInfo;

            return new QueryTimeoutException(
                $options === null
                    ? 'The query exceeded its time limit.'
                    : sprintf('The query exceeded its time limit of %d seconds and was cancelled.', $options->timeoutSeconds),
                sqlState: is_string($info[0] ?? null) ? $info[0] : null,
                engineCode: isset($info[1]) && $info[1] !== '' ? (string) $info[1] : null,
                previous: $exception,
            );
        }

        if ($this->isConnectionLost($exception)) {
            $this->disconnect();

            return new NotConnectedException('The connection to the database server was lost.');
        }

        $info = $exception->errorInfo;

        return new QueryExecutionException(
            $this->engineMessage($exception),
            sqlState: is_string($info[0] ?? null) ? $info[0] : null,
            engineCode: isset($info[1]) && $info[1] !== '' ? (string) $info[1] : null,
            previous: $exception,
        );
    }

    /**
     * The engine's own message without PDO's "SQLSTATE[…]" prefix.
     */
    protected function engineMessage(PDOException $exception): string
    {
        $info = $exception->errorInfo;
        $message = is_string($info[2] ?? null) && $info[2] !== '' ? $info[2] : $exception->getMessage();

        $message = (string) preg_replace('/^SQLSTATE\[[0-9A-Z]{5}\]:?\s*(\[[^\]]*\]\s*)?([^:]+:\s*\d+\s+)?/', '', $message);

        return trim($message) !== '' ? trim($message) : 'The database server returned an error.';
    }

    protected function elapsedMs(int $startedNs): float
    {
        return round((hrtime(true) - $startedNs) / 1_000_000, 3);
    }

    protected function safelyEndStatement(QueryOptions $options, bool $succeeded): void
    {
        if ($this->pdo === null) {
            return;
        }

        try {
            $this->endStatement($options, $succeeded);
        } catch (Throwable) {
            // Restoring session state failed: the connection can no longer be trusted
            // (it might stay read-only or keep a short timeout), so drop it.
            $this->disconnect();
        }
    }
}
