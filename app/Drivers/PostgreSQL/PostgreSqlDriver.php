<?php

declare(strict_types=1);

namespace App\Drivers\PostgreSQL;

use App\Contracts\Database\ServerMonitorInterface;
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
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\QueryResult;
use App\Drivers\Pdo\AbstractPdoDriver;
use App\Drivers\Pdo\TlsFiles;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\DriverFeature;
use App\Enums\SslMode;
use App\Exceptions\Database\AuthenticationFailedException;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\ConnectionTimeoutException;
use App\Exceptions\Database\DatabaseConnectionException;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\QueryExecutionException;
use App\Support\Sql\PdoPlaceholderEscaper;
use App\Support\Sql\SqlDialect;
use App\Support\Sql\SqlSplitter;
use PDO;
use PDOException;

/**
 * PostgreSQL driver (pdo_pgsql / libpq).
 *
 * - One connection = one database. Catalogue methods for another database throw;
 *   DatabaseConnectionManager::connection($config, $database) opens one per database.
 * - pdo_pgsql copies a whole result set into memory, so row-returning statements are
 *   run through a server-side cursor (DECLARE … CURSOR / FETCH n) to honour maxRows.
 *   Statements that cannot be declared as a cursor (INSERT, DDL…) run normally.
 * - Each statement runs in its own transaction with SET LOCAL statement_timeout;
 *   read-only statements use SET TRANSACTION READ ONLY (blocks DML and DDL) and are
 *   rolled back. Statements that cannot run in a transaction block (CREATE DATABASE,
 *   VACUUM…) are retried in autocommit mode with a session timeout, unless read-only.
 * - Transaction control from the user (BEGIN, COMMIT, ROLLBACK, SAVEPOINT…) runs as
 *   is, outside that wrapping. While the user's own transaction is open, statements run
 *   inside it (the cursor probe uses a savepoint), so ROLLBACK undoes them. Read-only
 *   statements are always wrapped and rolled back, so they cannot open a transaction.
 */
class PostgreSqlDriver extends AbstractPdoDriver implements ServerMonitorInterface
{
    use PostgreSqlObjectEditing;
    use PostgreSqlRowExport;
    use PostgreSqlRowImport;
    use PostgreSqlSchemaEditing;
    use PostgreSqlServerMonitor;

    private const CURSOR = 'dbstudio_cursor';

    /** First words of the statements that control the user's transaction. */
    private const TRANSACTION_CONTROL = ['BEGIN', 'START', 'COMMIT', 'END', 'ROLLBACK', 'ABORT', 'SAVEPOINT', 'RELEASE', 'PREPARE'];

    private const SYSTEM_SCHEMAS = ['pg_catalog', 'information_schema'];

    private const REFERENTIAL_ACTIONS = ['a' => 'NO ACTION', 'r' => 'RESTRICT', 'c' => 'CASCADE', 'n' => 'SET NULL', 'd' => 'SET DEFAULT'];

    private string $currentDatabase = '';

    private string $currentSchema = 'public';

    private int $versionNum = 0;

    public function type(): DatabaseType
    {
        return DatabaseType::PostgreSQL;
    }

    public function capabilities(): DriverCapabilities
    {
        return new DriverCapabilities([
            DriverFeature::Schemas,
            DriverFeature::Transactions,
            DriverFeature::TransactionalDdl,
            DriverFeature::Savepoints,
            DriverFeature::ReadOnlySessions,
            DriverFeature::QueryCancellation,
            DriverFeature::Explain,
            DriverFeature::StoredFunctions,
            ...($this->versionNum === 0 || $this->versionNum >= 110000 ? [DriverFeature::StoredProcedures] : []),
            DriverFeature::Triggers,
            DriverFeature::Sequences,
            DriverFeature::MaterializedViews,
            DriverFeature::Ssl,
            DriverFeature::RecordEditing,
            DriverFeature::SchemaEditing,
            DriverFeature::ObjectEditing,
            DriverFeature::DataExport,
            DriverFeature::DataImport,
            DriverFeature::ServerMonitoring,
        ], 63);
    }

    public function executeQuery(string $sql, array $bindings = [], ?QueryOptions $options = null): QueryResult
    {
        $options ??= new QueryOptions(timeoutSeconds: $this->config->queryTimeoutSeconds ?? 30);
        $pdo = $this->pdo();
        $started = hrtime(true);

        if ($bindings === []) {
            $sql = PdoPlaceholderEscaper::escape($sql);
        }

        if (! $options->readOnly) {
            if ($this->isTransactionControl($sql)) {
                return $this->executeTransactionControl($sql, $bindings, $options, $started);
            }

            if ($pdo->inTransaction()) {
                return $this->executeInUserTransaction($sql, $bindings, $options, $started);
            }
        }

        try {
            $pdo->beginTransaction();

            if ($options->readOnly) {
                $pdo->exec('SET TRANSACTION READ ONLY');
                $this->afterReadOnlyBegin($pdo);
            }

            $pdo->exec('SET LOCAL statement_timeout = '.($options->timeoutSeconds * 1000));
            $pdo->exec('SAVEPOINT dbstudio_probe');
            $result = $this->runAsCursor($sql, $bindings, $options, $started);

            if ($result === null && ! $options->readOnly && $this->runsNonQueriesOutsideTransaction()) {
                $pdo->rollBack();

                return $this->executeOutsideTransaction($sql, $bindings, $options, $started);
            }

            if ($result === null) {
                $pdo->exec('ROLLBACK TO SAVEPOINT dbstudio_probe');
                $statement = $pdo->prepare($sql);
                $this->bind($statement, $bindings);
                $statement->execute();
                $result = $this->readResult($statement, $options, $started);
            }

            $options->readOnly ? $pdo->rollBack() : $pdo->commit();

            return $result;
        } catch (PDOException $exception) {
            $this->rollBackQuietly();

            if (($exception->errorInfo[0] ?? null) === '25001' && ! $options->readOnly) {
                return $this->executeOutsideTransaction($sql, $bindings, $options, $started);
            }

            throw $this->classifyStatementError($exception, $options);
        }
    }

    public function getDatabases(): array
    {
        $rows = $this->select(
            'SELECT datname AS name, datistemplate AS is_template, pg_encoding_to_char(encoding) AS charset, datcollate AS collation
             FROM pg_database WHERE datallowconn ORDER BY datname',
        );

        return array_map(static fn (array $row): DatabaseInfo => new DatabaseInfo(
            name: (string) $row['name'],
            isSystem: (bool) $row['is_template'],
            charset: is_string($row['charset']) ? $row['charset'] : null,
            collation: is_string($row['collation']) ? $row['collation'] : null,
        ), $rows);
    }

    public function getSchemas(string $database): array
    {
        $this->assertCurrentDatabase($database);

        $rows = $this->select(
            "SELECT nspname AS name, pg_get_userbyid(nspowner) AS owner FROM pg_namespace
             WHERE nspname NOT LIKE 'pg\\_toast%' AND nspname NOT LIKE 'pg\\_temp\\_%'
             ORDER BY nspname",
        );

        $system = $this->systemSchemas();

        return array_map(static fn (array $row): SchemaInfo => new SchemaInfo(
            name: (string) $row['name'],
            isSystem: in_array($row['name'], $system, true),
            owner: is_string($row['owner']) ? $row['owner'] : null,
        ), $rows);
    }

    public function getTables(string $database, ?string $schema = null): array
    {
        $this->assertCurrentDatabase($database);
        $schema ??= $this->currentSchema;

        $rows = $this->select(
            "SELECT c.relname AS name, c.relkind AS kind, obj_description(c.oid, 'pg_class') AS comment, c.reltuples AS row_estimate
             FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relkind IN ('r', 'p', 'v', 'm', 'f')
             ORDER BY c.relname",
            [$schema],
        );

        return array_map(static function (array $row) use ($schema): TableInfo {
            $kind = match ($row['kind']) {
                'v' => DatabaseObjectType::View,
                'm' => DatabaseObjectType::MaterializedView,
                default => DatabaseObjectType::Table,
            };
            $estimate = is_numeric($row['row_estimate']) ? (int) $row['row_estimate'] : -1;

            return new TableInfo(
                name: (string) $row['name'],
                schema: $schema,
                kind: $kind,
                comment: is_string($row['comment']) ? $row['comment'] : null,
                rowEstimate: $kind === DatabaseObjectType::View || $estimate < 0 ? null : $estimate,
            );
        }, $rows);
    }

    public function getColumns(TableReference $table): array
    {
        [$schema, $name] = $this->resolve($table);
        $generated = $this->versionNum >= 120000 ? 'a.attgenerated' : "''";
        $identity = $this->versionNum >= 100000 ? 'a.attidentity' : "''";

        $rows = $this->select(
            "SELECT a.attname AS name, a.attnum AS position, format_type(a.atttypid, a.atttypmod) AS data_type,
                    NOT a.attnotnull AS nullable, pg_get_expr(d.adbin, d.adrelid) AS default_value,
                    {$identity} AS identity, {$generated} AS generated,
                    col_description(a.attrelid, a.attnum) AS comment,
                    CASE WHEN co.collname IS NOT NULL AND co.collname <> 'default' THEN co.collname END AS collation,
                    EXISTS (SELECT 1 FROM pg_index i WHERE i.indrelid = c.oid AND i.indisprimary AND a.attnum = ANY (i.indkey)) AS is_primary,
                    ic.character_maximum_length AS length, ic.numeric_precision AS numeric_precision, ic.numeric_scale AS numeric_scale
             FROM pg_attribute a
             JOIN pg_class c ON c.oid = a.attrelid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
             LEFT JOIN pg_collation co ON co.oid = a.attcollation
             LEFT JOIN information_schema.columns ic
                    ON ic.table_schema = n.nspname AND ic.table_name = c.relname AND ic.column_name = a.attname
             WHERE n.nspname = ? AND c.relname = ? AND a.attnum > 0 AND NOT a.attisdropped
             ORDER BY a.attnum",
            [$schema, $name],
        );

        return array_map(static function (array $row): ColumnInfo {
            $default = is_string($row['default_value']) ? $row['default_value'] : null;
            $isGenerated = $row['generated'] === 's';

            return new ColumnInfo(
                name: (string) $row['name'],
                position: (int) $row['position'],
                dataType: (string) $row['data_type'],
                nullable: (bool) $row['nullable'],
                defaultExpression: $isGenerated ? null : $default,
                autoIncrement: in_array($row['identity'], ['a', 'd'], true) || ($default !== null && str_starts_with($default, 'nextval(')),
                primaryKey: (bool) $row['is_primary'],
                length: is_numeric($row['length']) ? (int) $row['length'] : null,
                precision: is_numeric($row['numeric_precision']) ? (int) $row['numeric_precision'] : null,
                scale: is_numeric($row['numeric_scale']) ? (int) $row['numeric_scale'] : null,
                collation: is_string($row['collation']) ? $row['collation'] : null,
                comment: is_string($row['comment']) ? $row['comment'] : null,
                generationExpression: $isGenerated ? $default : null,
            );
        }, $rows);
    }

    public function getIndexes(TableReference $table): array
    {
        [$schema, $name] = $this->resolve($table);
        $keyCount = $this->versionNum >= 110000 ? 'i.indnkeyatts' : 'i.indnatts';

        $rows = $this->select(
            "SELECT ic.relname AS name, i.indisunique AS is_unique, i.indisprimary AS is_primary, am.amname AS method,
                    pg_get_expr(i.indpred, i.indrelid) AS predicate,
                    (SELECT string_agg(pg_get_indexdef(i.indexrelid, k, true), chr(31) ORDER BY k)
                       FROM generate_series(1, {$keyCount}) AS k) AS columns
             FROM pg_index i
             JOIN pg_class t ON t.oid = i.indrelid
             JOIN pg_namespace n ON n.oid = t.relnamespace
             JOIN pg_class ic ON ic.oid = i.indexrelid
             JOIN pg_am am ON am.oid = ic.relam
             WHERE n.nspname = ? AND t.relname = ?
             ORDER BY ic.relname",
            [$schema, $name],
        );

        return array_map(static fn (array $row): IndexInfo => new IndexInfo(
            name: (string) $row['name'],
            columns: $row['columns'] === null ? [] : explode(chr(31), (string) $row['columns']),
            unique: (bool) $row['is_unique'],
            primary: (bool) $row['is_primary'],
            method: is_string($row['method']) ? strtoupper($row['method']) : null,
            predicate: is_string($row['predicate']) ? $row['predicate'] : null,
        ), $rows);
    }

    public function getForeignKeys(TableReference $table): array
    {
        [$schema, $name] = $this->resolve($table);

        $rows = $this->select(
            "SELECT con.conname AS name, att.attname AS column_name, fn.nspname AS ref_schema, ft.relname AS ref_table,
                    fatt.attname AS ref_column, con.confupdtype AS on_update, con.confdeltype AS on_delete
             FROM pg_constraint con
             JOIN pg_class t ON t.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = t.relnamespace
             JOIN pg_class ft ON ft.oid = con.confrelid
             JOIN pg_namespace fn ON fn.oid = ft.relnamespace
             CROSS JOIN LATERAL unnest(con.conkey, con.confkey) WITH ORDINALITY AS k(attnum, fattnum, ord)
             JOIN pg_attribute att ON att.attrelid = con.conrelid AND att.attnum = k.attnum
             JOIN pg_attribute fatt ON fatt.attrelid = con.confrelid AND fatt.attnum = k.fattnum
             WHERE con.contype = 'f' AND n.nspname = ? AND t.relname = ?
             ORDER BY con.conname, k.ord",
            [$schema, $name],
        );

        /** @var array<string, array{columns: list<string>, refColumns: list<string>, ref: TableReference, onUpdate: string|null, onDelete: string|null}> $keys */
        $keys = [];

        foreach ($rows as $row) {
            $key = (string) $row['name'];
            $keys[$key] ??= [
                'columns' => [],
                'refColumns' => [],
                'ref' => new TableReference((string) $row['ref_table'], (string) $row['ref_schema'], $this->currentDatabase),
                'onUpdate' => self::REFERENTIAL_ACTIONS[(string) $row['on_update']] ?? null,
                'onDelete' => self::REFERENTIAL_ACTIONS[(string) $row['on_delete']] ?? null,
            ];
            $keys[$key]['columns'][] = (string) $row['column_name'];
            $keys[$key]['refColumns'][] = (string) $row['ref_column'];
        }

        $result = [];

        foreach ($keys as $key => $info) {
            $result[] = new ForeignKeyInfo($key, $info['columns'], $info['ref'], $info['refColumns'], $info['onUpdate'], $info['onDelete']);
        }

        return $result;
    }

    public function getRoutines(string $database, ?string $schema = null): array
    {
        $this->assertCurrentDatabase($database);
        $schema ??= $this->currentSchema;
        $kind = $this->routineKindExpression();

        $rows = $this->select(
            "SELECT p.oid::text AS oid, p.proname AS name, {$kind} AS kind,
                    pg_get_function_identity_arguments(p.oid) AS arguments,
                    CASE WHEN {$kind} = 'f' THEN pg_get_function_result(p.oid) END AS returns,
                    l.lanname AS language, obj_description(p.oid, 'pg_proc') AS comment
             FROM pg_proc p
             JOIN pg_namespace n ON n.oid = p.pronamespace
             JOIN pg_language l ON l.oid = p.prolang
             WHERE n.nspname = ? AND {$kind} IN ('f', 'p')
             ORDER BY p.proname, 4",
            [$schema],
        );

        return array_map(static fn (array $row): RoutineInfo => new RoutineInfo(
            name: (string) $row['name'],
            schema: $schema,
            kind: $row['kind'] === 'p' ? DatabaseObjectType::Procedure : DatabaseObjectType::Function,
            specificName: (string) $row['oid'],
            arguments: is_string($row['arguments']) ? $row['arguments'] : null,
            returnType: is_string($row['returns']) ? $row['returns'] : null,
            language: is_string($row['language']) ? $row['language'] : null,
            comment: is_string($row['comment']) ? $row['comment'] : null,
        ), $rows);
    }

    public function getTriggers(string $database, ?string $schema = null): array
    {
        $this->assertCurrentDatabase($database);
        $schema ??= $this->currentSchema;

        $rows = $this->select(
            'SELECT t.tgname AS name, c.relname AS table_name, t.tgtype AS type, t.tgenabled AS enabled
             FROM pg_trigger t
             JOIN pg_class c ON c.oid = t.tgrelid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND NOT t.tgisinternal
             ORDER BY t.tgname, c.relname',
            [$schema],
        );

        return array_map(static function (array $row) use ($schema): TriggerInfo {
            // pg_trigger.tgtype bits: 2 BEFORE, 4 INSERT, 8 DELETE, 16 UPDATE, 32 TRUNCATE, 64 INSTEAD OF.
            $type = (int) $row['type'];
            $events = array_values(array_filter([
                ($type & 4) !== 0 ? 'INSERT' : null,
                ($type & 16) !== 0 ? 'UPDATE' : null,
                ($type & 8) !== 0 ? 'DELETE' : null,
                ($type & 32) !== 0 ? 'TRUNCATE' : null,
            ]));

            return new TriggerInfo(
                name: (string) $row['name'],
                schema: $schema,
                table: (string) $row['table_name'],
                timing: match (true) {
                    ($type & 64) !== 0 => 'INSTEAD OF',
                    ($type & 2) !== 0 => 'BEFORE',
                    default => 'AFTER',
                },
                events: $events,
                // tgenabled: O (origin), R (replica), A (always), D (disabled).
                enabled: $row['enabled'] !== 'D',
            );
        }, $rows);
    }

    public function getRoutineDefinition(string $database, ?string $schema, DatabaseObjectType $kind, string $specificName): ?string
    {
        $this->assertCurrentDatabase($database);

        // An oid is an unsigned 32-bit integer; anything else cannot name a routine.
        if (preg_match('/^\d{1,10}$/', $specificName) !== 1 || (int) $specificName > 4294967295) {
            return null;
        }

        $kindExpression = $this->routineKindExpression();

        $rows = $this->select(
            "SELECT pg_get_functiondef(p.oid) AS definition
             FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
             WHERE p.oid = CAST(? AS oid) AND n.nspname = ? AND {$kindExpression} = ?",
            [$specificName, $schema ?? $this->currentSchema, $kind === DatabaseObjectType::Procedure ? 'p' : 'f'],
        );

        return $rows === [] ? null : (string) $rows[0]['definition'];
    }

    public function getTriggerDefinition(string $database, ?string $schema, string $table, string $name): ?string
    {
        $this->assertCurrentDatabase($database);

        $rows = $this->select(
            'SELECT pg_get_triggerdef(t.oid, true) AS definition
             FROM pg_trigger t
             JOIN pg_class c ON c.oid = t.tgrelid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relname = ? AND t.tgname = ? AND NOT t.tgisinternal',
            [$schema ?? $this->currentSchema, $table, $name],
        );

        return $rows === [] ? null : (string) $rows[0]['definition'].';';
    }

    protected function createPdo(ConnectionConfig $config): PDO
    {
        // Through a tunnel: connect to its local end (hostaddr), and keep the database's
        // own name as host, which is what verify_full checks the certificate against.
        $parts = [
            'host' => (string) ($config->tunnel !== null ? $config->host : $config->connectHost()),
            ...($config->tunnel !== null ? ['hostaddr' => $config->tunnel->address] : []),
            'port' => (string) ($config->connectPort() ?? 5432),
            'dbname' => $config->database !== null && $config->database !== '' ? $config->database : 'postgres',
            'connect_timeout' => (string) $config->connectTimeoutSeconds,
            'application_name' => 'dbstudio',
        ];

        $this->ensureReachable($parts['hostaddr'] ?? $parts['host'], (int) $parts['port'], $config->connectTimeoutSeconds);

        // libpq reads certificates from files only: they exist while the connection opens.
        return TlsFiles::with($config->ssl, function (array $files) use ($parts, $config): PDO {
            $parts += $this->sslParameters($config, $files);

            $dsn = 'pgsql:'.implode(';', array_map(
                fn (string $key, string $value): string => $key.'='.$this->conninfoValue($value),
                array_keys($parts),
                $parts,
            ));

            return new PDO($dsn, $config->username, $config->password());
        });
    }

    protected function afterConnect(ConnectionConfig $config): void
    {
        $row = $this->firstRow("SELECT current_database(), current_schema(), current_setting('server_version_num')::int, version()");

        $this->checkServer(is_array($row) && is_string($row[3]) ? $row[3] : '');
        $this->currentDatabase = is_array($row) ? (string) $row[0] : '';
        $this->currentSchema = is_array($row) && is_string($row[1]) ? $row[1] : 'public';
        $this->versionNum = is_array($row) ? (int) $row[2] : 0;
        $this->serverVersion = is_array($row) && is_string($row[3]) ? $row[3] : null;
    }

    /**
     * Refuse a server this driver must not treat as its own. CockroachDB speaks the
     * PostgreSQL protocol but differs in transactions, DDL and catalogues.
     *
     * @param  string  $version  What version() returned.
     */
    protected function checkServer(string $version): void
    {
        if (str_contains($version, 'CockroachDB')) {
            throw new ConnectionFailedException('This server is CockroachDB. Edit the connection and choose CockroachDB as its type.');
        }
    }

    /**
     * Schemas that belong to the server, not to the user.
     *
     * @return list<string>
     */
    protected function systemSchemas(): array
    {
        return self::SYSTEM_SCHEMAS;
    }

    /**
     * Session setup inside a read-only transaction, before the statement runs.
     *
     * @throws PDOException
     */
    protected function afterReadOnlyBegin(PDO $pdo): void {}

    /**
     * Whether a read-write statement that is not a query (DDL, DML) runs in an implicit
     * transaction instead of the wrapping one. PostgreSQL keeps it in the wrapper.
     */
    protected function runsNonQueriesOutsideTransaction(): bool
    {
        return false;
    }

    protected function classifyConnectError(PDOException $exception): DatabaseConnectionException
    {
        $message = $this->connectMessage($exception);
        $lower = strtolower($message);

        return match (true) {
            str_contains($lower, 'password authentication failed'),
            str_contains($lower, 'no password supplied'),
            str_contains($lower, 'authentication failed'),
            preg_match('/role ".*" does not exist/', $lower) === 1,
            str_contains($lower, 'no pg_hba.conf entry') => new AuthenticationFailedException($message),
            str_contains($lower, 'timeout expired'), str_contains($lower, 'timed out') => new ConnectionTimeoutException('The database server did not respond before the connection timeout.'),
            default => new ConnectionFailedException($message),
        };
    }

    protected function isEncrypted(): bool
    {
        try {
            $value = $this->firstRow('SELECT ssl FROM pg_stat_ssl WHERE pid = pg_backend_pid()')[0] ?? null;

            return $value === true || $value === 't';
        } catch (PDOException) {
            return false;
        }
    }

    protected function beginStatement(QueryOptions $options): void
    {
        // Not used: executeQuery() manages its own transaction.
    }

    protected function endStatement(QueryOptions $options, bool $succeeded): void {}

    protected function isTimeout(PDOException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === '57014';
    }

    protected function isConnectionLost(PDOException $exception): bool
    {
        $state = (string) ($exception->errorInfo[0] ?? '');

        return str_starts_with($state, '08') || in_array($state, ['57P01', '57P02', '57P03'], true);
    }

    protected function qualifiedTableName(TableReference $table): string
    {
        [$schema, $name] = $this->resolve($table);

        return $this->quoteIdentifier($schema).'.'.$this->quoteIdentifier($name);
    }

    protected function engineMessage(PDOException $exception): string
    {
        $message = parent::engineMessage($exception);

        return trim((string) preg_replace('/^(ERROR|FATAL):\s+/', '', $message));
    }

    /**
     * Try running the statement as a server-side cursor. Returns null when the statement
     * cannot be a cursor (it is not a query); nothing has been executed in that case.
     *
     * @param  array<int|string, scalar|null>  $bindings
     *
     * @throws PDOException When the query itself fails while fetching.
     */
    private function runAsCursor(string $sql, array $bindings, QueryOptions $options, int $started): ?QueryResult
    {
        $pdo = $this->pdo();

        try {
            $declare = $pdo->prepare('DECLARE '.self::CURSOR.' NO SCROLL CURSOR FOR '.$sql);
            $this->bind($declare, $bindings);
            $declare->execute();
        } catch (PDOException $exception) {
            // A serialization failure is about the transaction, not the statement: the
            // normal path would only meet an aborted transaction (CockroachDB cannot roll
            // back to the savepoint after it).
            if (($exception->errorInfo[0] ?? null) === '40001') {
                throw $exception;
            }

            // 42601 syntax error / 0A000 feature not supported: not a cursor-able query.
            // Any other error (e.g. unknown table) is reported by the normal path, which
            // re-raises it with accurate details.
            return null;
        }

        $fetch = $pdo->query('FETCH FORWARD '.($options->maxRows + 1).' FROM '.self::CURSOR);

        if ($fetch === false) {
            return null;
        }

        $result = $this->readResult($fetch, $options, $started);
        $pdo->exec('CLOSE '.self::CURSOR);

        return $result;
    }

    /**
     * "pid:backend start (µs since the epoch)". Backend pids are reused once a session
     * ends, so the start time identifies the session: cancelSession() refuses to signal a
     * later session that happens to have the same pid.
     */
    public function sessionId(): ?string
    {
        try {
            $row = $this->firstRow(
                'SELECT pid, (EXTRACT(EPOCH FROM backend_start) * 1000000)::bigint FROM pg_stat_activity WHERE pid = pg_backend_pid()',
            );
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }

        return isset($row[0], $row[1]) && is_numeric($row[0]) && is_numeric($row[1]) ? $row[0].':'.$row[1] : null;
    }

    public function cancelSession(string $sessionId): bool
    {
        if (preg_match('/^(\d{1,10}):(\d{1,20})$/', $sessionId, $parts) !== 1) {
            throw new QueryExecutionException('Invalid session id.');
        }

        try {
            // Only the session that ran the statement: same pid AND same start time.
            $statement = $this->pdo()->prepare(
                'SELECT pg_cancel_backend(pid) FROM pg_stat_activity WHERE pid = ? AND (EXTRACT(EPOCH FROM backend_start) * 1000000)::bigint = ?',
            );
            $statement->bindValue(1, (int) $parts[1], PDO::PARAM_INT);
            $statement->bindValue(2, $parts[2], PDO::PARAM_STR);
            $statement->execute();

            return in_array($statement->fetchColumn(), [true, 't', 1], true);
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }
    }

    protected function likeCondition(string $textExpression, bool $negate = false): string
    {
        return $textExpression.($negate ? ' NOT ILIKE ' : ' ILIKE ')."? ESCAPE '!'";
    }

    private function isTransactionControl(string $sql): bool
    {
        $words = (new SqlSplitter(SqlDialect::for(DatabaseType::PostgreSQL)))->leadingWords($sql, 2);

        return match ($words[0] ?? null) {
            null => false,
            // START TRANSACTION / PREPARE TRANSACTION; PREPARE name AS … is not.
            'START', 'PREPARE' => ($words[1] ?? null) === 'TRANSACTION',
            default => in_array($words[0], self::TRANSACTION_CONTROL, true),
        };
    }

    /**
     * BEGIN, COMMIT, ROLLBACK… run as sent. No statement timeout: they return at once,
     * and SET would fail inside a transaction aborted by an earlier error.
     *
     * @param  array<int|string, scalar|null>  $bindings
     */
    private function executeTransactionControl(string $sql, array $bindings, QueryOptions $options, int $started): QueryResult
    {
        try {
            $statement = $this->pdo()->prepare($sql);
            $this->bind($statement, $bindings);
            $statement->execute();

            return $this->readResult($statement, $options, $started);
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, $options);
        }
    }

    /**
     * A statement inside the user's open transaction: no commit or rollback here. An
     * error aborts the user's transaction, as it would in psql, until they ROLLBACK.
     *
     * @param  array<int|string, scalar|null>  $bindings
     */
    private function executeInUserTransaction(string $sql, array $bindings, QueryOptions $options, int $started): QueryResult
    {
        $pdo = $this->pdo();

        try {
            $pdo->exec('SET LOCAL statement_timeout = '.($options->timeoutSeconds * 1000));
            $pdo->exec('SAVEPOINT dbstudio_probe');
            $result = $this->runAsCursor($sql, $bindings, $options, $started);

            if ($result === null) {
                $pdo->exec('ROLLBACK TO SAVEPOINT dbstudio_probe');
                $statement = $pdo->prepare($sql);
                $this->bind($statement, $bindings);
                $statement->execute();
                $result = $this->readResult($statement, $options, $started);
            }

            $pdo->exec('RELEASE SAVEPOINT dbstudio_probe');

            return $result;
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, $options);
        }
    }

    /**
     * @param  array<int|string, scalar|null>  $bindings
     */
    private function executeOutsideTransaction(string $sql, array $bindings, QueryOptions $options, int $started): QueryResult
    {
        $pdo = $this->pdo();

        try {
            $pdo->exec('SET statement_timeout = '.($options->timeoutSeconds * 1000));
            $statement = $pdo->prepare($sql);
            $this->bind($statement, $bindings);
            $statement->execute();

            return $this->readResult($statement, $options, $started);
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, $options);
        } finally {
            try {
                $pdo->exec('RESET statement_timeout');
            } catch (PDOException) {
                $this->disconnect();
            }
        }
    }

    private function rollBackQuietly(): void
    {
        try {
            if ($this->pdo?->inTransaction() === true) {
                $this->pdo->rollBack();
            }
        } catch (PDOException) {
            $this->disconnect();
        }
    }

    /**
     * @return array{0: string, 1: string} Schema and table name.
     */
    protected function resolve(TableReference $table): array
    {
        if ($table->database !== null) {
            $this->assertCurrentDatabase($table->database);
        }

        return [$table->schema ?? $this->currentSchema, $table->name];
    }

    /**
     * pg_proc kind as a one-letter code: prokind exists from PostgreSQL 11 (which added
     * procedures); older servers only have functions, aggregates and window functions.
     */
    private function routineKindExpression(): string
    {
        return $this->versionNum >= 110000
            ? 'p.prokind'
            : "CASE WHEN p.proisagg THEN 'a' WHEN p.proiswindow THEN 'w' ELSE 'f' END";
    }

    private function assertCurrentDatabase(string $database): void
    {
        if ($database !== $this->currentDatabase) {
            throw new DatabaseDriverException(sprintf(
                'This connection is bound to database "%s"; open a connection to "%s" to inspect it.',
                $this->currentDatabase,
                $database,
            ));
        }
    }

    /**
     * @param  array{ca: string|null, cert: string|null, key: string|null}  $files  Paths from TlsFiles.
     * @return array<string, string>
     */
    private function sslParameters(ConnectionConfig $config, array $files): array
    {
        $mode = $config->ssl->mode ?? SslMode::Prefer;

        $parameters = ['sslmode' => match ($mode) {
            SslMode::Disable => 'disable',
            SslMode::Prefer => 'prefer',
            SslMode::Require => 'require',
            SslMode::VerifyCa => 'verify-ca',
            SslMode::VerifyFull => 'verify-full',
        }];

        if (in_array($mode, [SslMode::VerifyCa, SslMode::VerifyFull], true)) {
            if ($files['ca'] === null) {
                throw new ConnectionFailedException('Verifying the server needs its CA certificate. Upload it in the connection settings, or choose another mode.');
            }

            // Only here: with a root certificate, libpq "require" would verify too.
            $parameters['sslrootcert'] = $files['ca'];
        }

        if ($mode !== SslMode::Disable && $files['cert'] !== null && $files['key'] !== null) {
            $parameters['sslcert'] = $files['cert'];
            $parameters['sslkey'] = $files['key'];
        }

        return $parameters;
    }

    /**
     * libpq conninfo value: single-quoted with \ and ' escaped. pdo_pgsql turns ';' into
     * spaces, so values containing ';' or control characters are rejected outright.
     */
    private function conninfoValue(string $value): string
    {
        if (preg_match('/[;\x00-\x1F]/', $value) === 1) {
            throw new ConnectionFailedException('A connection setting contains characters that are not allowed.');
        }

        return "'".addcslashes($value, "'\\")."'";
    }

    private function connectMessage(PDOException $exception): string
    {
        $message = (string) preg_replace('/^SQLSTATE\[[0-9A-Z]{5}\]\s*(\[\d+\])?\s*/', '', $exception->getMessage());
        $message = (string) preg_replace('/\s+/', ' ', $message);

        return trim($message) !== '' ? trim($message) : 'Could not connect to the PostgreSQL server.';
    }
}
