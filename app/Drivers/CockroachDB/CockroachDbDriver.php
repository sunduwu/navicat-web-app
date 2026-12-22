<?php

declare(strict_types=1);

namespace App\Drivers\CockroachDB;

use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\SslConfig;
use App\Data\Database\DriverCapabilities;
use App\Data\Database\Metadata\ColumnInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\QueryResult;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Database\Schema\ColumnDefinition;
use App\Data\Database\Schema\DefaultValue;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\SchemaWarning;
use App\Data\Database\Schema\TableDefinition;
use App\Drivers\PostgreSQL\PostgreSqlDriver;
use App\Drivers\PostgreSQL\PostgreSqlSchemaGenerator;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\DefaultKind;
use App\Enums\DriverFeature;
use App\Enums\MaintenanceAction;
use App\Enums\SslMode;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Support\Sql\CreateStatementHead;
use PDO;
use PDOException;

/**
 * CockroachDB driver (pdo_pgsql: CockroachDB speaks the PostgreSQL protocol).
 *
 * What differs from PostgreSQL, as probed on v26.4:
 * - DDL is not transactional. With autocommit_before_ddl on (the default) DDL commits the
 *   transaction it is in, so a read-only transaction would let it through: read-only
 *   statements turn it off for their own transaction (SET LOCAL), and then every change
 *   is refused.
 * - Tables are schema_locked and ALTER COLUMN TYPE needs an implicit transaction, so
 *   read-write statements that are not queries run outside the wrapping transaction.
 * - No pg_cancel_backend: a running statement is cancelled with CANCEL QUERY, found
 *   through SHOW CLUSTER QUERIES by session id. A row-returning statement runs as
 *   DECLARE … CURSOR (so PHP never holds more than maxRows rows), and CockroachDB cannot
 *   interrupt that: cancelSession() then reports that nothing was interrupted, and the
 *   statement timeout ends it.
 * - pg_stat_ssl is empty, so whether the connection is encrypted is known from how it
 *   was opened ("prefer" tries TLS first, then plain text).
 * - Errors 40001 ask the client to retry: they are shown with the server's message and
 *   hint; nothing is retried here.
 */
class CockroachDbDriver extends PostgreSqlDriver
{
    use CockroachDbDataTransfer;
    use CockroachDbServerMonitor;

    /** Oldest supported release (major, minor). */
    private const MINIMUM = [24, 1];

    /** The cursor PostgreSqlDriver declares for row-returning statements. */
    private const CURSOR_NAME = 'dbstudio_cursor';

    private ?string $crdbSessionId = null;

    private bool $encrypted = false;

    public function type(): DatabaseType
    {
        return DatabaseType::CockroachDB;
    }

    public function capabilities(): DriverCapabilities
    {
        $features = array_values(array_filter(
            parent::capabilities()->features,
            static fn (DriverFeature $feature): bool => $feature !== DriverFeature::TransactionalDdl,
        ));

        return new DriverCapabilities($features, 63);
    }

    /**
     * Refuse a version() that is not CockroachDB 24.1 or later.
     *
     * @throws ConnectionFailedException
     */
    public static function requireSupportedVersion(string $version): void
    {
        if (preg_match('/CockroachDB \S+ v(\d+)\.(\d+)(?:\.\d+)?\S*/', $version, $parts) !== 1) {
            throw new ConnectionFailedException('This server does not report a CockroachDB version.');
        }

        if ([(int) $parts[1], (int) $parts[2]] < self::MINIMUM) {
            $release = preg_match('/v\d+\.\d+(?:\.\d+)?/', $parts[0], $tag) === 1 ? $tag[0] : $parts[0];

            throw new ConnectionFailedException(sprintf('CockroachDB 24.1 or later is required; this server is %s.', $release));
        }
    }

    protected function checkServer(string $version): void
    {
        self::requireSupportedVersion($version);
    }

    protected function createPdo(ConnectionConfig $config): PDO
    {
        $ssl = $config->ssl ?? new SslConfig;

        if ($ssl->mode !== SslMode::Prefer) {
            $pdo = parent::createPdo($config);
            $this->encrypted = $ssl->mode !== SslMode::Disable;

            return $pdo;
        }

        try {
            $pdo = parent::createPdo($config->withSsl($ssl->withMode(SslMode::Require)));
            $this->encrypted = true;

            return $pdo;
        } catch (PDOException $exception) {
            if (! str_contains(strtolower($exception->getMessage()), 'does not support ssl')) {
                throw $exception;
            }
        }

        $pdo = parent::createPdo($config->withSsl($ssl->withMode(SslMode::Disable)));
        $this->encrypted = false;

        return $pdo;
    }

    protected function afterConnect(ConnectionConfig $config): void
    {
        parent::afterConnect($config);

        // CockroachDB accepts a connection to a database that does not exist.
        if ($config->database !== null && $config->database !== '') {
            $exists = $this->firstRow('SELECT count(*) FROM [SHOW DATABASES] WHERE database_name = current_database()')[0] ?? 0;

            if ((int) $exists === 0) {
                throw new ConnectionFailedException(sprintf('The database "%s" does not exist.', $config->database));
            }
        }

        $id = $this->firstRow('SHOW session_id')[0] ?? null;
        $this->crdbSessionId = is_string($id) && preg_match('/^[0-9a-f]{32}$/', $id) === 1 ? $id : null;
    }

    public function disconnect(): void
    {
        parent::disconnect();
        $this->crdbSessionId = null;
        $this->encrypted = false;
    }

    protected function systemSchemas(): array
    {
        return [...parent::systemSchemas(), 'crdb_internal', 'pg_extension'];
    }

    /**
     * PostgreSQL's columns, plus what CockroachDB adds: hidden columns (the rowid of a table
     * without a primary key, left out of SELECT *) and unique_rowid() defaults, which the
     * server fills like an identity.
     */
    public function getColumns(TableReference $table): array
    {
        $columns = parent::getColumns($table);
        [$schema, $name] = $this->resolve($table);

        $hidden = array_map('strval', array_column($this->select(
            "SELECT column_name FROM information_schema.columns WHERE table_schema = ? AND table_name = ? AND is_hidden = 'YES'",
            [$schema, $name],
        ), 'column_name'));

        return array_map(static function (ColumnInfo $column) use ($hidden): ColumnInfo {
            $isHidden = in_array($column->name, $hidden, true);
            $rowId = $column->defaultExpression === 'unique_rowid()';

            if (! $isHidden && ! $rowId) {
                return $column;
            }

            return new ColumnInfo(
                name: $column->name,
                position: $column->position,
                dataType: $column->dataType,
                nullable: $column->nullable,
                defaultExpression: $column->defaultExpression,
                autoIncrement: $column->autoIncrement || $rowId,
                primaryKey: $column->primaryKey,
                length: $column->length,
                precision: $column->precision,
                scale: $column->scale,
                collation: $column->collation,
                comment: $column->comment,
                generationExpression: $column->generationExpression,
                hidden: $isHidden,
            );
        }, $columns);
    }

    /**
     * CockroachDB (v26.4) leaves a hidden column (rowid) out of a cursor's rows when it is
     * the last one selected, even by name or under an alias. Hidden columns are selected
     * first here, and each row is put back in the order asked for.
     */
    public function getTableData(TableReference $table, TableDataRequest $request, ?QueryOptions $options = null): QueryResult
    {
        $columns = $this->getColumns($table);
        $hidden = array_map(static fn (ColumnInfo $column): string => $column->name, array_filter($columns, static fn (ColumnInfo $column): bool => $column->hidden));
        $asked = $request->columns ?? array_map(static fn (ColumnInfo $column): string => $column->name, $columns);

        if ($hidden === [] || ! in_array($asked[array_key_last($asked)] ?? null, $hidden, true)) {
            return parent::getTableData($table, $request, $options);
        }

        $first = array_values(array_intersect($asked, $hidden));
        $order = [...$first, ...array_values(array_diff($asked, $hidden))];
        $result = parent::getTableData($table, new TableDataRequest(
            page: $request->page,
            perPage: $request->perPage,
            orderBy: $request->orderBy,
            columns: $order,
            withTotal: $request->withTotal,
            filter: $request->filter,
            search: $request->search,
        ), $options);

        // Position in the result of each column asked for.
        $positions = array_map(static fn (string $name): int => (int) array_search($name, $order, true), $asked);

        return new QueryResult(
            columns: array_map(static fn (int $position) => $result->columns[$position], $positions),
            rows: array_map(static fn (array $row): array => array_map(static fn (int $position): mixed => $row[$position] ?? null, $positions), $result->rows),
            executionTimeMs: $result->executionTimeMs,
            affectedRows: $result->affectedRows,
            truncated: $result->truncated,
            totalRows: $result->totalRows,
            messages: $result->messages,
            moreResults: $result->moreResults,
        );
    }

    protected function schemaGenerator(): PostgreSqlSchemaGenerator
    {
        return new CockroachDbSchemaGenerator($this->quoteIdentifier(...), fn (string $value): string => $this->literal($value), 180000);
    }

    /**
     * CockroachDB stores a text default with quotes or backslashes as an escape string,
     * e'it\'s'::text; PostgreSQL's reading handles the rest.
     */
    protected function designerDefault(string $default): DefaultValue
    {
        if (preg_match("/^e'((?:[^'\\\\]|\\\\.)*)'(?:::[A-Za-z_][A-Za-z0-9_ ]*(?:\(\d+(?:,\d+)?\))?(?:\[\])*)?$/s", $default, $match) === 1) {
            return new DefaultValue(DefaultKind::Literal, stripcslashes($match[1]));
        }

        return parent::designerDefault($default);
    }

    protected function schemaDdlIsTransactional(): bool
    {
        return false;
    }

    /** Views and routines roll back in a transaction once DDL no longer commits it. */
    protected function objectDdlIsTransactional(): bool
    {
        return true;
    }

    protected function afterObjectTransactionBegin(): void
    {
        $this->pdo()->exec('SET LOCAL autocommit_before_ddl = off');
    }

    /**
     * PostgreSQL's plan; triggers and materialized views run statement by statement
     * instead. CockroachDB creates and drops triggers only outside a transaction ("only
     * implemented in the declarative schema changer"), and a materialized view created in
     * a transaction is not in the catalog until it commits, so the save could not check
     * it. A failure after the DROP runs the old definition again, as on MySQL.
     */
    public function planObjectSave(?ObjectReference $existing, ?string $currentDefinition, ObjectReference $target, CreateStatementHead $head): ObjectSavePlan
    {
        if ($existing?->kind === DatabaseObjectType::Function) {
            $this->refuseTriggerFunctionInUse($existing);
        }

        $plan = parent::planObjectSave($existing, $currentDefinition, $target, $head);

        if (! in_array($head->kind, [DatabaseObjectType::Trigger, DatabaseObjectType::MaterializedView], true)) {
            return $plan;
        }

        $drops = $plan->path === 'drop_create' && $existing !== null;
        $restore = $drops && $currentDefinition !== null ? [$currentDefinition, ...array_slice($plan->statements, 2)] : [];

        return new ObjectSavePlan(
            statements: $plan->statements,
            warnings: [
                new SchemaWarning('non_atomic', sprintf(
                    'CockroachDB cannot change a %s inside a transaction: it is dropped and created again. If that fails, the original is restored.',
                    $head->kind === DatabaseObjectType::Trigger ? 'trigger' : 'materialized view',
                ), false),
                ...$plan->warnings,
            ],
            atomic: false,
            path: $plan->path,
            restore: $restore,
            dropIndex: $drops ? 0 : null,
            session: $plan->session,
        );
    }

    /**
     * CockroachDB cannot replace a function a trigger uses ("cannot replace a trigger
     * function with an active trigger"), and its triggers cannot be dropped and created
     * in the same transaction as the function.
     *
     * @throws SchemaChangeRejectedException unsupported_change
     */
    private function refuseTriggerFunctionInUse(ObjectReference $function): void
    {
        $oid = $this->routineOid($function);
        $triggers = $oid === null ? [] : array_column($this->select('SELECT tgname FROM pg_trigger WHERE tgfoid = CAST(? AS oid) ORDER BY tgname', [$oid]), 'tgname');

        if ($triggers !== []) {
            throw new SchemaChangeRejectedException(sprintf(
                'CockroachDB cannot change a trigger function while a trigger uses it (%s): drop the trigger, save the function, then create the trigger again.',
                implode(', ', array_map(static fn (mixed $name): string => '“'.$name.'”', $triggers)),
            ), 'unsupported_change');
        }
    }

    /**
     * CockroachDB writes a routine's definition as CREATE FUNCTION (PostgreSQL: CREATE OR
     * REPLACE), so saving it unchanged would drop and create it again under a new oid.
     * Written as CREATE OR REPLACE, it is replaced in place and keeps its grants.
     */
    public function readObjectDefinition(ObjectReference $object): ?string
    {
        $definition = parent::readObjectDefinition($object);

        if ($definition === null || ! in_array($object->kind, [DatabaseObjectType::Function, DatabaseObjectType::Procedure], true)) {
            return $definition;
        }

        return (string) preg_replace('/^CREATE\s+(FUNCTION|PROCEDURE)\b/i', 'CREATE OR REPLACE $1', $definition, 1);
    }

    /**
     * Versions of a routine's overloads, to tell which one a CREATE OR REPLACE changed:
     * CockroachDB has no xmin, so the version is a hash of the definition.
     */
    protected function routineVersions(ObjectReference $routine): array
    {
        if (! in_array($routine->kind, [DatabaseObjectType::Function, DatabaseObjectType::Procedure], true)) {
            return [];
        }

        $rows = $this->select(
            'SELECT p.oid::text AS oid, md5(pg_get_functiondef(p.oid)) AS version FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = ? AND p.proname = ?',
            [$routine->schema ?? 'public', $routine->name],
        );

        return array_map(strval(...), array_column($rows, 'version', 'oid'));
    }

    /** Views, routines and triggers; no VACUUM or OPTIMIZE in CockroachDB. */
    public function objectEditorInfo(): array
    {
        $kinds = ['view', 'materialized_view', 'function', 'procedure', 'trigger'];

        return [
            'kinds' => $kinds,
            'rename' => $kinds,
            'triggerToggle' => true,
            'maintenance' => ['analyze'],
            'definerClause' => false,
        ];
    }

    public function planMaintenance(TableReference $table, MaintenanceAction $action): SchemaChangePlan
    {
        if ($action !== MaintenanceAction::Analyze) {
            throw new SchemaChangeRejectedException('CockroachDB has no VACUUM or OPTIMIZE: it compacts and collects garbage on its own. Use Analyze to refresh statistics.', 'unsupported_change');
        }

        return parent::planMaintenance($table, $action);
    }

    /**
     * PostgreSQL's definition without hidden columns: the rowid of a table created
     * without a primary key is CockroachDB's, so such a table has no key of its own here.
     */
    public function readTableDefinition(TableReference $table): ?TableDefinition
    {
        $definition = parent::readTableDefinition($table);

        if ($definition === null) {
            return null;
        }

        $hidden = array_map(
            static fn (ColumnInfo $column): string => $column->name,
            array_filter($this->getColumns($definition->table), static fn (ColumnInfo $column): bool => $column->hidden),
        );

        if ($hidden === []) {
            return $definition;
        }

        $keyIsHidden = $definition->primaryKey !== [] && array_diff($definition->primaryKey, $hidden) === [];

        return new TableDefinition(
            table: $definition->table,
            columns: array_values(array_filter($definition->columns, static fn (ColumnDefinition $column): bool => ! in_array($column->name, $hidden, true))),
            primaryKey: $keyIsHidden ? [] : $definition->primaryKey,
            indexes: $definition->indexes,
            foreignKeys: $definition->foreignKeys,
            options: $definition->options,
            primaryKeyName: $keyIsHidden ? null : $definition->primaryKeyName,
            checkConstraints: $definition->checkConstraints,
        );
    }

    protected function isEncrypted(): bool
    {
        return $this->encrypted;
    }

    protected function afterReadOnlyBegin(PDO $pdo): void
    {
        $pdo->exec('SET LOCAL autocommit_before_ddl = off');
    }

    protected function runsNonQueriesOutsideTransaction(): bool
    {
        return true;
    }

    /** "crdb:" and the 32 hex digits of SHOW session_id. */
    public function sessionId(): ?string
    {
        $this->pdo();

        return $this->crdbSessionId === null ? null : 'crdb:'.$this->crdbSessionId;
    }

    public function cancelSession(string $sessionId): bool
    {
        if (preg_match('/^crdb:([0-9a-f]{32})$/', $sessionId, $parts) !== 1) {
            throw new QueryExecutionException('Invalid session id.');
        }

        try {
            $pdo = $this->pdo();
            $find = $pdo->prepare('SELECT query_id, query FROM [SHOW CLUSTER QUERIES] WHERE session_id = ?');
            $find->bindValue(1, $parts[1], PDO::PARAM_STR);
            $find->execute();
            $cancelled = false;

            foreach ($find->fetchAll(PDO::FETCH_NUM) as [$queryId, $query]) {
                // CockroachDB ignores CANCEL QUERY (and CANCEL SESSION) while a cursor is
                // being declared: say nothing was interrupted; the statement timeout ends it.
                if (! is_string($queryId) || (is_string($query) && str_starts_with(ltrim($query), 'DECLARE '.self::CURSOR_NAME))) {
                    continue;
                }

                $cancel = $pdo->prepare('CANCEL QUERY IF EXISTS ?');
                $cancel->bindValue(1, $queryId, PDO::PARAM_STR);
                $cancel->execute();
                $cancelled = true;
            }

            return $cancelled;
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }
    }
}
