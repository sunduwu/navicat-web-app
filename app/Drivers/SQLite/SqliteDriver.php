<?php

declare(strict_types=1);

namespace App\Drivers\SQLite;

use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\DriverCapabilities;
use App\Data\Database\Metadata\ColumnInfo;
use App\Data\Database\Metadata\DatabaseInfo;
use App\Data\Database\Metadata\ForeignKeyInfo;
use App\Data\Database\Metadata\IndexInfo;
use App\Data\Database\Metadata\TableInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Metadata\TriggerInfo;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\QueryResult;
use App\Drivers\Pdo\AbstractPdoDriver;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\DriverFeature;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\ConnectionTimeoutException;
use App\Exceptions\Database\DatabaseConnectionException;
use App\Exceptions\Database\QueryExecutionException;
use PDO;
use PDOException;

/**
 * SQLite driver (pdo_sqlite).
 *
 * - The file must already exist inside a directory allowed by ConnectionPolicy; the
 *   driver opens it without SQLITE_OPEN_CREATE so a typo never creates an empty file.
 * - "Databases" are the attached databases (main and temp); no schemas. ATTACH and
 *   VACUUM INTO are refused (SqliteStatementGuard): they would reach files outside the
 *   allowed directories. Statement batches are refused rather than silently truncated.
 * - Read-only statements use PRAGMA query_only, which rejects every write and DDL.
 * - SQLite has no server-side statement timeout reachable from PDO. The configured
 *   timeout is used as the busy timeout (waiting for locks); long-running statements are
 *   bounded only by PHP's execution limits. QueryCancellation is not advertised.
 */
class SqliteDriver extends AbstractPdoDriver
{
    use SqliteObjectEditing;
    use SqliteRowExport;
    use SqliteRowImport;
    use SqliteSchemaEditing;

    public function type(): DatabaseType
    {
        return DatabaseType::SQLite;
    }

    public function capabilities(): DriverCapabilities
    {
        return new DriverCapabilities([
            DriverFeature::Transactions,
            DriverFeature::TransactionalDdl,
            DriverFeature::Savepoints,
            DriverFeature::ReadOnlySessions,
            DriverFeature::Explain,
            DriverFeature::Triggers,
            DriverFeature::RecordEditing,
            DriverFeature::SchemaEditing,
            DriverFeature::ObjectEditing,
            DriverFeature::DataExport,
            DriverFeature::DataImport,
        ], 1024);
    }

    /**
     * @throws QueryExecutionException
     */
    public function executeQuery(string $sql, array $bindings = [], ?QueryOptions $options = null): QueryResult
    {
        SqliteStatementGuard::assertAllowed($sql);

        return parent::executeQuery($sql, $bindings, $options);
    }

    public function getDatabases(): array
    {
        $rows = $this->select('SELECT name FROM pragma_database_list ORDER BY seq');

        return array_map(static fn (array $row): DatabaseInfo => new DatabaseInfo(
            name: (string) $row['name'],
            isSystem: $row['name'] === 'temp',
        ), $rows);
    }

    public function getSchemas(string $database): array
    {
        return [];
    }

    public function getTables(string $database, ?string $schema = null): array
    {
        $master = $this->qualifiedMaster($database);

        $rows = $this->select(
            "SELECT name, type FROM {$master}
             WHERE type IN ('table', 'view') AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\'
             ORDER BY name",
        );

        return array_map(static fn (array $row): TableInfo => new TableInfo(
            name: (string) $row['name'],
            kind: $row['type'] === 'view' ? DatabaseObjectType::View : DatabaseObjectType::Table,
        ), $rows);
    }

    public function getColumns(TableReference $table): array
    {
        $rows = $this->select(
            'SELECT cid, name, type, "notnull" AS not_null, dflt_value, pk, hidden FROM pragma_table_xinfo(?, ?) ORDER BY cid',
            [$table->name, $this->databaseOf($table)],
        );

        $primaryKeyColumns = array_filter($rows, static fn (array $row): bool => (int) $row['pk'] > 0);
        $generatedExpressions = $this->generatedColumnExpressions($table, $rows);

        return array_map(static function (array $row) use ($primaryKeyColumns, $generatedExpressions): ColumnInfo {
            $type = (string) $row['type'];
            $isPrimary = (int) $row['pk'] > 0;
            // An INTEGER PRIMARY KEY column is an alias of the rowid and auto-assigned.
            $isRowId = $isPrimary && count($primaryKeyColumns) === 1 && strtoupper($type) === 'INTEGER';

            return new ColumnInfo(
                name: (string) $row['name'],
                position: (int) $row['cid'] + 1,
                dataType: $type,
                nullable: (int) $row['not_null'] === 0 && ! $isPrimary,
                defaultExpression: is_string($row['dflt_value']) ? $row['dflt_value'] : null,
                autoIncrement: $isRowId,
                primaryKey: $isPrimary,
                generationExpression: $generatedExpressions[(string) $row['name']] ?? null,
            );
        }, $rows);
    }

    public function getIndexes(TableReference $table): array
    {
        $database = $this->databaseOf($table);
        $indexes = $this->select(
            'SELECT name, "unique" AS is_unique, origin, partial FROM pragma_index_list(?, ?) ORDER BY name',
            [$table->name, $database],
        );

        $result = [];

        foreach ($indexes as $index) {
            $columns = $this->select(
                'SELECT name FROM pragma_index_info(?, ?) ORDER BY seqno',
                [(string) $index['name'], $database],
            );

            $result[] = new IndexInfo(
                name: (string) $index['name'],
                columns: array_map(static fn (array $column): string => $column['name'] === null ? '(expression)' : (string) $column['name'], $columns),
                unique: (int) $index['is_unique'] === 1,
                primary: $index['origin'] === 'pk',
                method: 'BTREE',
            );
        }

        // A rowid alias primary key has no entry in pragma_index_list.
        if (! array_filter($result, static fn (IndexInfo $index): bool => $index->primary)) {
            $pk = array_values(array_filter($this->getColumns($table), static fn (ColumnInfo $column): bool => $column->primaryKey));

            if ($pk !== []) {
                $result[] = new IndexInfo('PRIMARY', array_map(static fn (ColumnInfo $column): string => $column->name, $pk), true, true, 'ROWID');
            }
        }

        return $result;
    }

    public function getForeignKeys(TableReference $table): array
    {
        $database = $this->databaseOf($table);
        $rows = $this->select(
            'SELECT id, seq, "table" AS ref_table, "from" AS column_name, "to" AS ref_column, on_update, on_delete
             FROM pragma_foreign_key_list(?, ?) ORDER BY id, seq',
            [$table->name, $database],
        );

        /** @var array<int, array{columns: list<string>, refColumns: list<string|null>, table: string, onUpdate: string, onDelete: string}> $keys */
        $keys = [];

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $keys[$id] ??= ['columns' => [], 'refColumns' => [], 'table' => (string) $row['ref_table'], 'onUpdate' => (string) $row['on_update'], 'onDelete' => (string) $row['on_delete']];
            $keys[$id]['columns'][] = (string) $row['column_name'];
            $keys[$id]['refColumns'][] = $row['ref_column'] === null ? null : (string) $row['ref_column'];
        }

        $result = [];

        foreach ($keys as $id => $key) {
            $reference = new TableReference($key['table'], null, $database);

            // "REFERENCES parent" without columns targets the parent's primary key.
            $refColumns = in_array(null, $key['refColumns'], true)
                ? array_map(static fn (ColumnInfo $column): string => $column->name, array_values(array_filter($this->getColumns($reference), static fn (ColumnInfo $column): bool => $column->primaryKey)))
                : array_map('strval', $key['refColumns']);

            $result[] = new ForeignKeyInfo(
                name: sprintf('fk_%s_%d', $table->name, $id),
                columns: $key['columns'],
                referencedTable: $reference,
                referencedColumns: $refColumns,
                onUpdate: $key['onUpdate'],
                onDelete: $key['onDelete'],
            );
        }

        return $result;
    }

    /**
     * SQLite has no stored procedures or functions (application-defined functions live
     * in the client, not the database file).
     */
    public function getRoutines(string $database, ?string $schema = null): array
    {
        return [];
    }

    public function getTriggers(string $database, ?string $schema = null): array
    {
        $master = $this->qualifiedMaster($database);

        $rows = $this->select("SELECT name, tbl_name, sql FROM {$master} WHERE type = 'trigger' ORDER BY name");

        return array_map(static function (array $row): TriggerInfo {
            [$timing, $event] = self::triggerTimingAndEvent((string) $row['sql']);

            return new TriggerInfo(
                name: (string) $row['name'],
                schema: null,
                table: (string) $row['tbl_name'],
                timing: $timing,
                events: $event === null ? [] : [$event],
            );
        }, $rows);
    }

    public function getRoutineDefinition(string $database, ?string $schema, DatabaseObjectType $kind, string $specificName): ?string
    {
        return null;
    }

    public function getTriggerDefinition(string $database, ?string $schema, string $table, string $name): ?string
    {
        $master = $this->qualifiedMaster($database);

        $rows = $this->select(
            "SELECT sql FROM {$master} WHERE type = 'trigger' AND tbl_name = ? AND name = ?",
            [$table, $name],
        );

        return $rows === [] ? null : rtrim((string) $rows[0]['sql'], "; \n").';';
    }

    /**
     * Timing and event from a trigger's stored CREATE statement (SQLite keeps no
     * structured trigger catalogue). Only used for display; BEFORE is SQLite's default.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private static function triggerTimingAndEvent(string $sql): array
    {
        $identifier = '(?:"(?:[^"]|"")*"|`(?:[^`]|``)*`|\[[^\]]*\]|[^\s."`\[]+)';
        $pattern = '/^\s*CREATE\s+(?:TEMP(?:ORARY)?\s+)?TRIGGER\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:'.$identifier.'\s*\.\s*)?'
            .$identifier.'\s+(BEFORE\s+|AFTER\s+|INSTEAD\s+OF\s+)?(DELETE|INSERT|UPDATE)\b/i';

        if (preg_match($pattern, $sql, $match) !== 1) {
            return [null, null];
        }

        $timing = strtoupper((string) preg_replace('/\s+/', ' ', trim($match[1])));

        return [$timing === '' ? 'BEFORE' : $timing, strtoupper($match[2])];
    }

    protected function createPdo(ConnectionConfig $config): PDO
    {
        $path = (string) $config->filePath;

        if (! is_file($path)) {
            throw new ConnectionFailedException('The SQLite database file does not exist.');
        }

        return new PDO('sqlite:'.$path, null, null, [
            PDO::ATTR_TIMEOUT => $config->queryTimeoutSeconds,
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READWRITE,
        ]);
    }

    protected function afterConnect(ConnectionConfig $config): void
    {
        $version = $this->firstRow('SELECT sqlite_version()')[0] ?? null;
        $this->serverVersion = 'SQLite '.(is_string($version) ? $version : 'unknown');
        // Validate that the file really is an SQLite database (opening is lazy).
        $this->firstRow('SELECT COUNT(*) FROM sqlite_master');
        $this->pdo()->exec('PRAGMA foreign_keys = ON');
    }

    protected function classifyConnectError(PDOException $exception): DatabaseConnectionException
    {
        $message = strtolower($exception->getMessage());

        return match (true) {
            str_contains($message, 'file is not a database') => new ConnectionFailedException('The file is not an SQLite database.'),
            str_contains($message, 'database is locked') => new ConnectionTimeoutException('The SQLite database is locked by another process.'),
            str_contains($message, 'unable to open') => new ConnectionFailedException('The SQLite database file could not be opened.'),
            default => new ConnectionFailedException($this->engineMessage($exception)),
        };
    }

    protected function isEncrypted(): bool
    {
        return false;
    }

    /**
     * pdo_sqlite does not see a transaction opened by a BEGIN statement, so ask the
     * engine: BEGIN fails inside a transaction, and an empty one is rolled back at once.
     */
    public function inTransaction(): bool
    {
        $pdo = $this->pdo();

        try {
            $pdo->exec('BEGIN');
        } catch (PDOException $exception) {
            if (str_contains($exception->getMessage(), 'within a transaction')) {
                return true;
            }

            throw $this->classifyStatementError($exception, null);
        }

        $pdo->exec('ROLLBACK');

        return false;
    }

    protected function beginStatement(QueryOptions $options): void
    {
        $this->pdo()->setAttribute(PDO::ATTR_TIMEOUT, $options->timeoutSeconds);

        if ($options->readOnly) {
            $this->pdo()->exec('PRAGMA query_only = ON');
        }
    }

    protected function endStatement(QueryOptions $options, bool $succeeded): void
    {
        if ($options->readOnly) {
            // Like the other engines: a read-only statement never leaves a transaction open.
            if ($this->inTransaction()) {
                $this->pdo()->exec('ROLLBACK');
            }

            $this->pdo()->exec('PRAGMA query_only = OFF');
        }
    }

    protected function isTimeout(PDOException $exception): bool
    {
        // SQLITE_BUSY after the busy timeout elapsed.
        return str_contains(strtolower($exception->getMessage()), 'database is locked');
    }

    protected function isConnectionLost(PDOException $exception): bool
    {
        return false;
    }

    /**
     * SQLite before 3.23 has no TRUE/FALSE keywords; booleans are integers anyway.
     */
    protected function literal(bool|int|float|string|null $value): string
    {
        return is_bool($value) ? ($value ? '1' : '0') : parent::literal($value);
    }

    protected function qualifiedTableName(TableReference $table): string
    {
        return $this->quoteIdentifier($this->databaseOf($table)).'.'.$this->quoteIdentifier($table->name);
    }

    /**
     * pdo_sqlite reports storage classes as native_type ("string", "integer"); the
     * declared column type is more useful for binary detection.
     */
    protected function nativeTypeOf(array $meta): ?string
    {
        $declared = $meta['sqlite:decl_type'] ?? null;

        return is_string($declared) && $declared !== '' ? strtolower($declared) : parent::nativeTypeOf($meta);
    }

    private function databaseOf(TableReference $table): string
    {
        return $table->database ?? $table->schema ?? 'main';
    }

    private function qualifiedMaster(string $database): string
    {
        $known = array_map(static fn (DatabaseInfo $info): string => $info->name, $this->getDatabases());

        if (! in_array($database, $known, true)) {
            throw new ConnectionFailedException(sprintf('Database "%s" is not attached to this connection.', $database));
        }

        return $database === 'temp' ? 'sqlite_temp_master' : $this->quoteIdentifier($database).'.sqlite_master';
    }

    /**
     * pragma_table_xinfo marks generated columns (hidden 2/3) but does not expose the
     * expression; it is read from the table's CREATE statement.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, string>
     */
    private function generatedColumnExpressions(TableReference $table, array $rows): array
    {
        $generated = array_filter($rows, static fn (array $row): bool => in_array((int) $row['hidden'], [2, 3], true));

        if ($generated === []) {
            return [];
        }

        $master = $this->qualifiedMaster($this->databaseOf($table));
        $sql = (string) ($this->select("SELECT sql FROM {$master} WHERE type = 'table' AND name = ?", [$table->name])[0]['sql'] ?? '');
        $expressions = [];

        foreach ($generated as $row) {
            $name = preg_quote((string) $row['name'], '/');

            if (preg_match('/["`\[]?'.$name.'["`\]]?[^,]*?\bAS\s*\((.+?)\)\s*(STORED|VIRTUAL)?\s*(,|\)\s*$)/is', $sql, $match) === 1) {
                $expressions[(string) $row['name']] = trim($match[1]);
            }
        }

        return $expressions;
    }
}
