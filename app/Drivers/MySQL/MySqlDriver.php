<?php

declare(strict_types=1);

namespace App\Drivers\MySQL;

use App\Contracts\Database\ServerMonitorInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\DriverCapabilities;
use App\Data\Database\Metadata\ColumnInfo;
use App\Data\Database\Metadata\DatabaseInfo;
use App\Data\Database\Metadata\ForeignKeyInfo;
use App\Data\Database\Metadata\IndexInfo;
use App\Data\Database\Metadata\RoutineInfo;
use App\Data\Database\Metadata\TableInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Metadata\TriggerInfo;
use App\Data\Database\Query\QueryOptions;
use App\Drivers\Pdo\AbstractPdoDriver;
use App\Drivers\Pdo\TlsFiles;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\DriverFeature;
use App\Enums\SslMode;
use App\Exceptions\Database\AuthenticationFailedException;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\ConnectionNotAllowedException;
use App\Exceptions\Database\ConnectionTimeoutException;
use App\Exceptions\Database\DatabaseConnectionException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\QueryTimeoutException;
use PDO;
use PDOException;
use Throwable;

/**
 * MySQL driver (pdo_mysql / mysqlnd).
 *
 * The MySQL protocol is shared with MariaDB, and users often register a MariaDB server
 * as "MySQL" (or the reverse). The driver therefore detects the actual server flavour
 * after connecting and uses the matching mechanisms:
 * - statement timeout: MySQL max_execution_time (SELECT only, 5.7.8+) vs MariaDB
 *   max_statement_time (all statements, 10.1+);
 * - generated columns: information_schema.COLUMNS.GENERATION_EXPRESSION exists on
 *   MySQL 5.7+ and MariaDB 10.2+ only;
 * - column defaults: MariaDB 10.2.7+ reports quoted literals and the string 'NULL'.
 *
 * Read-only statements use SET SESSION TRANSACTION READ ONLY, which blocks DML and DDL.
 * (START TRANSACTION READ ONLY does not stop DDL: DDL commits implicitly first.)
 */
class MySqlDriver extends AbstractPdoDriver implements ServerMonitorInterface
{
    use MySqlObjectEditing;
    use MySqlRowExport;
    use MySqlRowImport;
    use MySqlSchemaEditing;
    use MySqlServerMonitor;

    /** System schemas hidden by default in the explorer. */
    protected const SYSTEM_DATABASES = ['information_schema', 'mysql', 'performance_schema', 'sys'];

    protected bool $isMariaDb = false;

    /** The session's sql_mode while row edits run in strict mode (see beginTransaction()). */
    private ?string $sqlModeBeforeEdits = null;

    protected bool $hasGenerationExpression = false;

    public function type(): DatabaseType
    {
        return DatabaseType::MySQL;
    }

    public function capabilities(): DriverCapabilities
    {
        $features = [
            DriverFeature::MultipleDatabases,
            DriverFeature::Transactions,
            DriverFeature::Savepoints,
            DriverFeature::ReadOnlySessions,
            DriverFeature::QueryCancellation,
            DriverFeature::Explain,
            DriverFeature::StoredProcedures,
            DriverFeature::StoredFunctions,
            DriverFeature::Triggers,
            DriverFeature::Events,
            DriverFeature::RecordEditing,
            DriverFeature::SchemaEditing,
            DriverFeature::ObjectEditing,
            DriverFeature::DataExport,
            DriverFeature::DataImport,
            DriverFeature::ServerMonitoring,
        ];

        if ($this->isMariaDb && $this->serverVersionAtLeast('10.3.0')) {
            $features[] = DriverFeature::Sequences;
        }

        return new DriverCapabilities($features, 64);
    }

    public function quoteIdentifier(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }

    public function getDatabases(): array
    {
        $rows = $this->select(
            'SELECT SCHEMA_NAME AS name, DEFAULT_CHARACTER_SET_NAME AS charset, DEFAULT_COLLATION_NAME AS collation
             FROM information_schema.SCHEMATA ORDER BY SCHEMA_NAME',
        );

        return array_map(fn (array $row): DatabaseInfo => new DatabaseInfo(
            name: (string) $row['name'],
            isSystem: in_array(strtolower((string) $row['name']), static::SYSTEM_DATABASES, true),
            charset: $this->nullableString($row['charset']),
            collation: $this->nullableString($row['collation']),
        ), $rows);
    }

    public function getSchemas(string $database): array
    {
        // MySQL has no schema level: a "schema" is a database.
        return [];
    }

    public function getTables(string $database, ?string $schema = null): array
    {
        $rows = $this->select(
            'SELECT TABLE_NAME AS name, TABLE_TYPE AS type, TABLE_COMMENT AS comment, TABLE_ROWS AS row_estimate, ENGINE AS engine
             FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME',
            [$database],
        );

        return array_map(fn (array $row): TableInfo => new TableInfo(
            name: (string) $row['name'],
            schema: null,
            kind: str_contains(strtoupper((string) $row['type']), 'VIEW') ? DatabaseObjectType::View : DatabaseObjectType::Table,
            comment: $this->nullableString($row['comment']),
            rowEstimate: is_numeric($row['row_estimate']) ? (int) $row['row_estimate'] : null,
            engine: $this->nullableString($row['engine']),
        ), $rows);
    }

    public function getColumns(TableReference $table): array
    {
        $generation = $this->hasGenerationExpression ? 'GENERATION_EXPRESSION' : 'NULL';

        $rows = $this->select(
            "SELECT COLUMN_NAME AS name, ORDINAL_POSITION AS position, COLUMN_TYPE AS data_type, IS_NULLABLE AS nullable,
                    COLUMN_DEFAULT AS default_value, EXTRA AS extra, COLUMN_KEY AS column_key,
                    CHARACTER_MAXIMUM_LENGTH AS length, NUMERIC_PRECISION AS numeric_precision, NUMERIC_SCALE AS numeric_scale,
                    COLLATION_NAME AS collation, COLUMN_COMMENT AS comment, {$generation} AS generation
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
             ORDER BY ORDINAL_POSITION",
            [$this->databaseOf($table), $table->name],
        );

        return array_map(function (array $row): ColumnInfo {
            $extra = strtolower((string) $row['extra']);
            $generation = $this->nullableString($row['generation']);

            return new ColumnInfo(
                name: (string) $row['name'],
                position: (int) $row['position'],
                dataType: (string) $row['data_type'],
                nullable: strtoupper((string) $row['nullable']) === 'YES',
                defaultExpression: $this->normalizeDefault($row['default_value']),
                autoIncrement: str_contains($extra, 'auto_increment'),
                primaryKey: strtoupper((string) $row['column_key']) === 'PRI',
                length: is_numeric($row['length']) ? (int) min((float) $row['length'], PHP_INT_MAX) : null,
                precision: is_numeric($row['numeric_precision']) ? (int) $row['numeric_precision'] : null,
                scale: is_numeric($row['numeric_scale']) ? (int) $row['numeric_scale'] : null,
                collation: $this->nullableString($row['collation']),
                comment: $this->nullableString($row['comment']),
                generationExpression: $generation,
            );
        }, $rows);
    }

    public function getIndexes(TableReference $table): array
    {
        $rows = $this->select(
            'SELECT INDEX_NAME AS name, NON_UNIQUE AS non_unique, SEQ_IN_INDEX AS seq, COLUMN_NAME AS column_name,
                    SUB_PART AS sub_part, INDEX_TYPE AS method
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
             ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [$this->databaseOf($table), $table->name],
        );

        /** @var array<string, array{unique: bool, method: string|null, columns: list<string>}> $indexes */
        $indexes = [];

        foreach ($rows as $row) {
            $name = (string) $row['name'];
            $column = $row['column_name'] === null ? '(expression)' : (string) $row['column_name'];

            if (is_numeric($row['sub_part'])) {
                $column .= '('.(int) $row['sub_part'].')';
            }

            $indexes[$name] ??= ['unique' => (int) $row['non_unique'] === 0, 'method' => $this->nullableString($row['method']), 'columns' => []];
            $indexes[$name]['columns'][] = $column;
        }

        $result = [];

        foreach ($indexes as $name => $index) {
            $result[] = new IndexInfo($name, $index['columns'], $index['unique'], $name === 'PRIMARY', $index['method']);
        }

        return $result;
    }

    public function getForeignKeys(TableReference $table): array
    {
        // Two queries, not a join: MariaDB evaluates a join of information_schema views
        // by reading the metadata of every table on the server (seconds on busy servers),
        // while each query alone is limited to this table.
        $rows = $this->select(
            'SELECT CONSTRAINT_NAME AS name, COLUMN_NAME AS column_name, REFERENCED_TABLE_SCHEMA AS ref_database,
                    REFERENCED_TABLE_NAME AS ref_table, REFERENCED_COLUMN_NAME AS ref_column
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL
             ORDER BY CONSTRAINT_NAME, ORDINAL_POSITION',
            [$this->databaseOf($table), $table->name],
        );

        /** @var array<string, array{on_update: mixed, on_delete: mixed}> $rules */
        $rules = [];

        if ($rows !== []) {
            foreach ($this->select(
                'SELECT CONSTRAINT_NAME AS name, UPDATE_RULE AS on_update, DELETE_RULE AS on_delete
                 FROM information_schema.REFERENTIAL_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = ? AND TABLE_NAME = ?',
                [$this->databaseOf($table), $table->name],
            ) as $rule) {
                $rules[(string) $rule['name']] = ['on_update' => $rule['on_update'], 'on_delete' => $rule['on_delete']];
            }
        }

        /** @var array<string, array{columns: list<string>, refColumns: list<string>, ref: TableReference, onUpdate: string|null, onDelete: string|null}> $keys */
        $keys = [];

        foreach ($rows as $row) {
            $name = (string) $row['name'];
            $keys[$name] ??= [
                'columns' => [],
                'refColumns' => [],
                'ref' => new TableReference((string) $row['ref_table'], null, $this->nullableString($row['ref_database'])),
                'onUpdate' => $this->nullableString($rules[$name]['on_update'] ?? null),
                'onDelete' => $this->nullableString($rules[$name]['on_delete'] ?? null),
            ];
            $keys[$name]['columns'][] = (string) $row['column_name'];
            $keys[$name]['refColumns'][] = (string) $row['ref_column'];
        }

        $result = [];

        foreach ($keys as $name => $key) {
            $result[] = new ForeignKeyInfo($name, $key['columns'], $key['ref'], $key['refColumns'], $key['onUpdate'], $key['onDelete']);
        }

        return $result;
    }

    public function getRoutines(string $database, ?string $schema = null): array
    {
        $rows = $this->select(
            'SELECT ROUTINE_NAME AS name, ROUTINE_TYPE AS type, DTD_IDENTIFIER AS returns, ROUTINE_BODY AS language,
                    ROUTINE_COMMENT AS comment
             FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ?
             ORDER BY ROUTINE_NAME, ROUTINE_TYPE',
            [$database],
        );
        $arguments = $this->routineArguments($database);

        return array_map(function (array $row) use ($arguments): RoutineInfo {
            $isFunction = strtoupper((string) $row['type']) === 'FUNCTION';
            $name = (string) $row['name'];

            return new RoutineInfo(
                name: $name,
                schema: null,
                kind: $isFunction ? DatabaseObjectType::Function : DatabaseObjectType::Procedure,
                specificName: $name,
                arguments: implode(', ', $arguments[($isFunction ? 'FUNCTION' : 'PROCEDURE').':'.$name] ?? []),
                returnType: $isFunction ? $this->nullableString($row['returns']) : null,
                language: $this->nullableString($row['language']),
                comment: $this->nullableString($row['comment']),
            );
        }, $rows);
    }

    public function getTriggers(string $database, ?string $schema = null): array
    {
        $rows = $this->select(
            'SELECT TRIGGER_NAME AS name, EVENT_OBJECT_TABLE AS table_name, ACTION_TIMING AS timing, EVENT_MANIPULATION AS event
             FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?
             ORDER BY TRIGGER_NAME',
            [$database],
        );

        return array_map(fn (array $row): TriggerInfo => new TriggerInfo(
            name: (string) $row['name'],
            schema: null,
            table: (string) $row['table_name'],
            timing: $this->nullableString($row['timing']),
            events: [strtoupper((string) $row['event'])],
        ), $rows);
    }

    public function getRoutineDefinition(string $database, ?string $schema, DatabaseObjectType $kind, string $specificName): ?string
    {
        $type = $kind === DatabaseObjectType::Function ? 'FUNCTION' : 'PROCEDURE';

        $exists = $this->select(
            'SELECT 1 AS found FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? AND ROUTINE_NAME = ? AND ROUTINE_TYPE = ?',
            [$database, $specificName, $type],
        );

        if ($exists === []) {
            return null;
        }

        try {
            // Identifiers are quoted (SHOW cannot take bound parameters).
            $rows = $this->select("SHOW CREATE {$type} ".$this->quoteIdentifier($database).'.'.$this->quoteIdentifier($specificName));
        } catch (QueryTimeoutException $exception) {
            throw $exception;
        } catch (QueryExecutionException) {
            // Refused by the server (privileges). Timeouts and lost connections
            // (NotConnectedException) propagate: they must not be cached as "hidden".
            return '';
        }

        $create = $rows[0]['Create '.ucfirst(strtolower($type))] ?? null;

        // NULL when the account is neither the definer nor allowed to read routine bodies.
        return is_string($create) ? $create : '';
    }

    public function getTriggerDefinition(string $database, ?string $schema, string $table, string $name): ?string
    {
        $rows = $this->select(
            'SELECT ACTION_TIMING AS timing, EVENT_MANIPULATION AS event, ACTION_ORIENTATION AS orientation, ACTION_STATEMENT AS body
             FROM information_schema.TRIGGERS
             WHERE TRIGGER_SCHEMA = ? AND EVENT_OBJECT_TABLE = ? AND TRIGGER_NAME = ?',
            [$database, $table, $name],
        );

        if ($rows === []) {
            return null;
        }

        $row = $rows[0];

        return sprintf(
            "CREATE TRIGGER %s %s %s ON %s FOR EACH %s\n%s",
            $this->quoteIdentifier($name),
            strtoupper((string) $row['timing']),
            strtoupper((string) $row['event']),
            $this->quoteIdentifier($table),
            strtoupper((string) ($row['orientation'] ?? 'ROW')),
            (string) $row['body'],
        );
    }

    /** TLS mode of the connection being opened (for the message of a failed connect). */
    private ?SslMode $connectingTls = null;

    protected function createPdo(ConnectionConfig $config): PDO
    {
        if ($config->tunnel !== null && $config->ssl?->mode === SslMode::VerifyFull) {
            throw new ConnectionNotAllowedException(DatabaseType::TUNNEL_VERIFY_FULL_MESSAGE);
        }

        $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $config->connectHost(), $config->connectPort() ?? 3306);

        if ($config->database !== null && $config->database !== '') {
            $dsn .= ';dbname='.$this->dsnValue($config->database);
        }

        $mode = $config->ssl->mode ?? SslMode::Disable;
        $this->connectingTls = $mode;

        if ($mode === SslMode::Disable) {
            return $this->openPdo($dsn, $config, []);
        }

        // mysqlnd reads certificates from files only: they exist while the connection opens.
        return TlsFiles::with($config->ssl, function (array $files) use ($dsn, $config, $mode): PDO {
            if ($mode !== SslMode::Prefer) {
                return $this->openPdo($dsn, $config, $this->tlsOptions($mode, $files));
            }

            // mysqlnd has no "preferred" TLS: try it, and only a failed handshake falls back.
            try {
                return $this->openPdo($dsn, $config, $this->tlsOptions(SslMode::Require, $files));
            } catch (PDOException $exception) {
                if (! $this->isTlsRefusal($exception)) {
                    throw $exception;
                }

                return $this->openPdo($dsn, $config, []);
            }
        });
    }

    /**
     * @param  array<int, mixed>  $tls
     */
    private function openPdo(string $dsn, ConnectionConfig $config, array $tls): PDO
    {
        // mysqlnd also reports TLS failures as PHP warnings; the PDOException carries them.
        set_error_handler(static fn (): bool => true);

        try {
            return new PDO($dsn, $config->username, $config->password(), $tls + $this->connectOptions($config));
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param  array{ca: string|null, cert: string|null, key: string|null}  $files
     * @return array<int, mixed>
     */
    private function tlsOptions(SslMode $mode, array $files): array
    {
        $options = [];

        if ($files['cert'] !== null && $files['key'] !== null) {
            $options[PDO::MYSQL_ATTR_SSL_CERT] = $files['cert'];
            $options[PDO::MYSQL_ATTR_SSL_KEY] = $files['key'];
        }

        if ($mode === SslMode::Require || $mode === SslMode::Prefer) {
            // Encrypt without checking the certificate; a cipher list is what turns TLS on.
            return $options + [PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false, PDO::MYSQL_ATTR_SSL_CIPHER => 'DEFAULT'];
        }

        if ($files['ca'] === null) {
            throw new ConnectionFailedException('Verifying the server needs its CA certificate. Upload it in the connection settings, or choose another mode.');
        }

        // Verifying always checks the host name too in mysqlnd (verify_ca is not offered).
        return $options + [PDO::MYSQL_ATTR_SSL_CA => $files['ca'], PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
    }

    private function isTlsRefusal(PDOException $exception): bool
    {
        $code = $this->mysqlErrorNumber($exception);

        return $code === 2006 || $code === 2026 || ($code === 2002 && stripos($exception->getMessage(), 'SSL') !== false);
    }

    /**
     * @return array<int, mixed>
     */
    private function connectOptions(ConnectionConfig $config): array
    {
        return [
            PDO::ATTR_TIMEOUT => $config->connectTimeoutSeconds,
            // One statement per call: never allow "stacked" statements.
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
            // Stream rows instead of copying the whole result into PHP memory.
            PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
            // Emulated prepares support every statement type (SHOW, CALL, DDL…); values
            // are still escaped by the client library, never interpolated by us.
            PDO::ATTR_EMULATE_PREPARES => true,
            PDO::MYSQL_ATTR_LOCAL_INFILE => false,
        ];
    }

    protected function afterConnect(ConnectionConfig $config): void
    {
        // Unbuffered mode: every cursor must be closed before the next statement.
        $version = $this->firstRow('SELECT VERSION()')[0] ?? '';
        $version = is_string($version) ? $version : '';
        $this->serverVersion = $version;
        $this->isMariaDb = stripos($version, 'mariadb') !== false;

        $probe = $this->firstRow(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = 'information_schema' AND TABLE_NAME = 'COLUMNS' AND COLUMN_NAME = 'GENERATION_EXPRESSION'",
        );
        $this->hasGenerationExpression = is_numeric($probe[0] ?? null) && (int) $probe[0] > 0;
    }

    protected function classifyConnectError(PDOException $exception): DatabaseConnectionException
    {
        $message = $exception->getMessage();
        $code = $this->mysqlErrorNumber($exception);
        $clean = $this->engineMessage($exception);
        $mode = $this->connectingTls;

        return match (true) {
            $this->isTlsRefusal($exception) && $mode !== null && $mode !== SslMode::Disable => new ConnectionFailedException(
                in_array($mode, [SslMode::VerifyCa, SslMode::VerifyFull], true)
                    ? 'The TLS connection failed: the server certificate is not signed by the uploaded CA certificate, or does not name the host. Check the host name and the CA, or whether the server accepts TLS.'
                    : 'The TLS connection failed: the server does not accept TLS connections.',
            ),
            in_array($code, [1045, 1044, 1698, 1251], true) => new AuthenticationFailedException($clean),
            $this->looksLikeTimeout($message) => new ConnectionTimeoutException('The database server did not respond before the connection timeout.'),
            $code === 1049 => new ConnectionFailedException($clean),
            default => new ConnectionFailedException($clean),
        };
    }

    protected function isEncrypted(): bool
    {
        try {
            $row = $this->firstRow("SHOW SESSION STATUS LIKE 'Ssl_cipher'");

            return is_string($row[1] ?? null) && $row[1] !== '';
        } catch (PDOException) {
            return false;
        }
    }

    protected function beginStatement(QueryOptions $options): void
    {
        $pdo = $this->pdo();

        if ($this->isMariaDb) {
            // Seconds, may be fractional; applies to every statement type.
            $pdo->exec('SET SESSION max_statement_time = '.$options->timeoutSeconds);
        } elseif ($this->serverVersionAtLeast('5.7.8')) {
            // Milliseconds; MySQL applies it to read-only SELECT statements only.
            $pdo->exec('SET SESSION max_execution_time = '.($options->timeoutSeconds * 1000));
        }

        if ($options->readOnly) {
            $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        }
    }

    protected function endStatement(QueryOptions $options, bool $succeeded): void
    {
        if ($options->readOnly) {
            $pdo = $this->pdo();

            // START TRANSACTION READ WRITE overrides the session's READ ONLY default for
            // that transaction: never let a read-only statement leave one open for the
            // statements that follow it on this connection.
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }

            $pdo->exec('SET SESSION TRANSACTION READ WRITE');
        }
    }

    public function sessionId(): ?string
    {
        try {
            $row = $this->firstRow('SELECT CONNECTION_ID()');
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }

        return isset($row[0]) && is_numeric($row[0]) ? (string) $row[0] : null;
    }

    public function cancelSession(string $sessionId): bool
    {
        if (preg_match('/^\d{1,20}$/', $sessionId) !== 1) {
            throw new QueryExecutionException('Invalid session id.');
        }

        try {
            // KILL takes no bound parameter; the id is digits only. QUERY keeps the session.
            $this->pdo()->exec('KILL QUERY '.$sessionId);

            return true;
        } catch (PDOException $exception) {
            // 1094: unknown thread id (the statement already finished and the session closed).
            if ($this->mysqlErrorNumber($exception) === 1094) {
                return false;
            }

            throw $this->classifyStatementError($exception, null);
        }
    }

    protected function isTimeout(PDOException $exception): bool
    {
        // 1969: MariaDB max_statement_time; 3024: MySQL max_execution_time; 1317: interrupted.
        return in_array($this->mysqlErrorNumber($exception), [1969, 3024, 1317], true);
    }

    protected function isConnectionLost(PDOException $exception): bool
    {
        return in_array($this->mysqlErrorNumber($exception), [2006, 2013, 2055], true);
    }

    protected function qualifiedTableName(TableReference $table): string
    {
        return $this->quoteIdentifier($this->databaseOf($table)).'.'.$this->quoteIdentifier($table->name);
    }

    /**
     * Row edits run in strict mode whatever the server's sql_mode: an invalid value
     * (NULL in a NOT NULL column, text in a number, a value too long) is then an error
     * that rolls the edits back, not a silent conversion with a warning.
     */
    public function beginTransaction(): void
    {
        try {
            $mode = $this->firstRow('SELECT @@SESSION.sql_mode')[0] ?? '';
            $this->pdo()->exec("SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'STRICT_ALL_TABLES')");
            $this->sqlModeBeforeEdits = is_string($mode) ? $mode : '';
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }

        try {
            parent::beginTransaction();
        } catch (Throwable $exception) {
            $this->restoreSqlMode();

            throw $exception;
        }
    }

    public function commitTransaction(): void
    {
        try {
            parent::commitTransaction();
        } finally {
            $this->restoreSqlMode();
        }
    }

    public function rollBackTransaction(): void
    {
        parent::rollBackTransaction();
        $this->restoreSqlMode();
    }

    public function disconnect(): void
    {
        parent::disconnect();
        $this->sqlModeBeforeEdits = null;
    }

    private function restoreSqlMode(): void
    {
        if ($this->sqlModeBeforeEdits === null || $this->pdo === null) {
            return;
        }

        $mode = $this->sqlModeBeforeEdits;
        $this->sqlModeBeforeEdits = null;

        try {
            $this->pdo->exec('SET SESSION sql_mode = '.$this->pdo->quote($mode));
        } catch (PDOException) {
            // The session's settings are unknown now: do not reuse it.
            $this->disconnect();
        }
    }

    protected function beginTransactionSql(): string
    {
        return 'START TRANSACTION';
    }

    protected function insertDefaultsSql(string $qualifiedTable): string
    {
        return 'INSERT INTO '.$qualifiedTable.' () VALUES ()';
    }

    /**
     * CHAR takes the connection's collation, which is case-insensitive by default.
     */
    protected function textExpression(string $quotedColumn): string
    {
        return 'CAST('.$quotedColumn.' AS CHAR)';
    }

    protected function nativeTypeOf(array $meta): ?string
    {
        $type = parent::nativeTypeOf($meta);

        // mysqlnd reports TEXT columns as "blob" too; binary detection then relies on
        // the bytes (invalid UTF-8) instead of the type name.
        return $type !== null && str_contains($type, 'blob') ? 'lob' : $type;
    }

    /**
     * MariaDB 10.2.7+ stores defaults as expressions: string literals are quoted and a
     * NULL default is reported as the string "NULL". MySQL reports the raw literal.
     */
    protected function normalizeDefault(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = (string) $value;

        return $this->isMariaDb && strtoupper($value) === 'NULL' ? null : $value;
    }

    protected function databaseOf(TableReference $table): string
    {
        $database = $table->database ?? $this->config?->database;

        if ($database === null || $database === '') {
            throw new ConnectionFailedException('A database must be selected to inspect a table.');
        }

        return $database;
    }

    protected function serverVersionAtLeast(string $minimum): bool
    {
        if ($this->serverVersion === null || preg_match('/^(\d+\.\d+\.\d+)/', $this->serverVersion, $match) !== 1) {
            return false;
        }

        return version_compare($match[1], $minimum, '>=');
    }

    protected function nullableString(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }

    /**
     * Argument lists of every routine in a database, keyed "PROCEDURE:name" /
     * "FUNCTION:name" (one query instead of one per routine).
     *
     * @return array<string, list<string>>
     */
    private function routineArguments(string $database): array
    {
        $rows = $this->select(
            'SELECT SPECIFIC_NAME AS name, ROUTINE_TYPE AS type, PARAMETER_MODE AS mode, PARAMETER_NAME AS parameter,
                    DTD_IDENTIFIER AS data_type
             FROM information_schema.PARAMETERS
             WHERE SPECIFIC_SCHEMA = ? AND ORDINAL_POSITION > 0
             ORDER BY SPECIFIC_NAME, ROUTINE_TYPE, ORDINAL_POSITION',
            [$database],
        );

        $arguments = [];

        foreach ($rows as $row) {
            $key = strtoupper((string) $row['type']).':'.$row['name'];
            $arguments[$key][] = trim(implode(' ', array_filter([
                $this->nullableString($row['mode']),
                $this->nullableString($row['parameter']),
                $this->nullableString($row['data_type']),
            ])));
        }

        return $arguments;
    }

    private function mysqlErrorNumber(PDOException $exception): ?int
    {
        $info = $exception->errorInfo;

        if (isset($info[1]) && is_numeric($info[1])) {
            return (int) $info[1];
        }

        return preg_match('/SQLSTATE\[[0-9A-Z]{5}\]\s*\[(\d+)\]/', $exception->getMessage(), $match) === 1 ? (int) $match[1] : null;
    }

    private function looksLikeTimeout(string $message): bool
    {
        $message = strtolower($message);

        return str_contains($message, 'timed out')
            || str_contains($message, 'timeout')
            || str_contains($message, 'did not properly respond after a period of time');
    }

    /**
     * Reject DSN metacharacters so a database name cannot inject DSN parameters.
     */
    private function dsnValue(string $value): string
    {
        if (preg_match('/[;=\x00-\x1F]/', $value) === 1) {
            throw new ConnectionFailedException('The database name contains characters that are not allowed.');
        }

        return $value;
    }
}
