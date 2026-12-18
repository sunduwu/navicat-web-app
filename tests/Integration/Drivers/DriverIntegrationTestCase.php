<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\RecordEditorInterface;
use App\Contracts\Database\SchemaEditorInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Metadata\IndexInfo;
use App\Data\Database\Metadata\TableInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\BinaryValue;
use App\Data\Database\Query\FilterCondition;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\QueryResult;
use App\Data\Database\Query\RowFilter;
use App\Data\Database\Query\SortClause;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Database\Records\RowChange;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\TableDefinition;
use App\Enums\DatabaseObjectType;
use App\Enums\DriverFeature;
use App\Enums\FilterOperator;
use App\Enums\SortDirection;
use App\Enums\TableAction;
use App\Exceptions\Database\NotConnectedException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\QueryTimeoutException;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Contract tests every driver must pass against a REAL database server.
 *
 * Each engine subclass provides connection settings (from .env.testing), a scratch
 * database it creates and drops itself, and engine-specific fixture DDL. Nothing here
 * is mocked: a test that cannot reach its server is skipped with the reason, never
 * passed.
 *
 * Fixture (created in the scratch database):
 *   dbs_customers(id PK auto, name NOT NULL, email UNIQUE, created_at, note NULL)
 *   dbs_orders(id PK auto, customer_id FK → dbs_customers ON DELETE CASCADE, total, payload binary)
 *   index dbs_orders_total_idx on dbs_orders(total)
 *   view dbs_big_customers
 */
#[Group('integration')]
abstract class DriverIntegrationTestCase extends TestCase
{
    protected DatabaseDriverInterface $driver;

    private bool $fixtureCreated = false;

    abstract protected function makeDriver(): DatabaseDriverInterface;

    /**
     * Settings for the scratch database. Calls markTestSkipped() when the server is
     * not configured.
     *
     * @param  array<string, mixed>  $overrides  Named ConnectionConfig arguments.
     */
    abstract protected function config(array $overrides = []): ConnectionConfig;

    /**
     * Create the scratch database / file and the fixture objects.
     */
    abstract protected function createFixture(): void;

    abstract protected function dropFixture(): void;

    /**
     * Database name the fixture lives in, as getDatabases() reports it.
     */
    abstract protected function fixtureDatabase(): string;

    /**
     * Schema the fixture lives in, or null for engines without schemas.
     */
    protected function fixtureSchema(): ?string
    {
        return null;
    }

    /**
     * A statement that runs for several seconds, to exercise statement timeouts.
     */
    abstract protected function slowStatement(): string;

    /**
     * A statement that opens a read-write transaction, overriding a read-only default
     * where the engine allows it.
     */
    protected function readWriteTransactionStatement(): string
    {
        return 'BEGIN';
    }

    private function notes(string $note): int
    {
        return $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM dbs_customers WHERE note = ?', [$note]));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(); // skips when the server is not configured
        $this->fixtureCreated = true; // set first: a half-created fixture is still dropped
        $this->createFixture();
        $this->driver = $this->makeDriver();
        $this->driver->connect($this->config());
    }

    protected function tearDown(): void
    {
        if (isset($this->driver)) {
            $this->driver->disconnect();
        }

        if ($this->fixtureCreated) {
            $this->dropFixture();
        }

        parent::tearDown();
    }

    protected function table(string $name): TableReference
    {
        return new TableReference($name, $this->fixtureSchema(), $this->fixtureDatabase());
    }

    /**
     * The first cell of a result as an integer (COUNT(*) is a string on some engines).
     */
    protected function firstInt(QueryResult $result): int
    {
        $value = $result->rows[0][0] ?? null;
        $this->assertTrue(is_int($value) || is_numeric($value), 'Expected a numeric first cell.');

        return (int) $value;
    }

    protected function env(string $key): ?string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        return is_string($value) ? $value : null;
    }

    public function test_connects_and_reports_server_version(): void
    {
        $this->assertTrue($this->driver->isConnected());
        $this->assertTrue($this->driver->ping());
        $this->assertNotEmpty($this->driver->serverVersion());

        $result = $this->driver->testConnection();
        $this->assertTrue($result->success);
        $this->assertNotEmpty($result->serverVersion);
    }

    public function test_disconnect_closes_the_connection(): void
    {
        $this->driver->disconnect();

        $this->assertFalse($this->driver->isConnected());
        $this->assertFalse($this->driver->ping());

        $this->expectException(NotConnectedException::class);
        $this->driver->executeQuery('SELECT 1');
    }

    public function test_reconnect_after_disconnect(): void
    {
        $this->driver->disconnect();
        $this->driver->connect($this->config());

        $this->assertSame(1, $this->firstInt($this->driver->executeQuery('SELECT 1')));
    }

    public function test_lists_the_fixture_database_and_tables(): void
    {
        $databases = array_map(static fn ($db): string => $db->name, $this->driver->getDatabases());
        $this->assertContains($this->fixtureDatabase(), $databases);

        $tables = $this->driver->getTables($this->fixtureDatabase(), $this->fixtureSchema());
        $byName = [];
        foreach ($tables as $table) {
            $byName[$table->name] = $table;
        }

        $this->assertArrayHasKey('dbs_customers', $byName);
        $this->assertArrayHasKey('dbs_orders', $byName);
        $this->assertArrayHasKey('dbs_big_customers', $byName);
        $this->assertSame(DatabaseObjectType::Table, $byName['dbs_orders']->kind);
        $this->assertSame(DatabaseObjectType::View, $byName['dbs_big_customers']->kind);
    }

    public function test_reads_column_metadata(): void
    {
        $columns = [];
        foreach ($this->driver->getColumns($this->table('dbs_customers')) as $column) {
            $columns[$column->name] = $column;
        }

        $this->assertSame(['id', 'name', 'email', 'created_at', 'note'], array_keys($columns));

        $this->assertTrue($columns['id']->primaryKey);
        $this->assertTrue($columns['id']->autoIncrement);
        $this->assertFalse($columns['id']->nullable);
        $this->assertFalse($columns['name']->nullable);
        $this->assertTrue($columns['note']->nullable);
        $this->assertNull($columns['note']->defaultExpression);
        $this->assertNotNull($columns['created_at']->defaultExpression);
        $this->assertSame(1, $columns['id']->position);
        $this->assertSame(5, $columns['note']->position);
    }

    public function test_reads_indexes(): void
    {
        $indexes = [];
        foreach ($this->driver->getIndexes($this->table('dbs_orders')) as $index) {
            $indexes[$index->name] = $index;
        }

        $primary = array_values(array_filter($indexes, static fn (IndexInfo $index): bool => $index->primary));
        $this->assertCount(1, $primary);
        $this->assertSame(['id'], $primary[0]->columns);
        $this->assertTrue($primary[0]->unique);

        $this->assertArrayHasKey('dbs_orders_total_idx', $indexes);
        $this->assertSame(['total'], $indexes['dbs_orders_total_idx']->columns);
        $this->assertFalse($indexes['dbs_orders_total_idx']->unique);

        $unique = array_filter(
            $this->driver->getIndexes($this->table('dbs_customers')),
            static fn (IndexInfo $index): bool => $index->unique && ! $index->primary,
        );
        $this->assertSame([['email']], array_values(array_map(static fn (IndexInfo $index): array => $index->columns, $unique)));
    }

    public function test_reads_foreign_keys(): void
    {
        $keys = $this->driver->getForeignKeys($this->table('dbs_orders'));

        $this->assertCount(1, $keys);
        $this->assertSame(['customer_id'], $keys[0]->columns);
        $this->assertSame('dbs_customers', $keys[0]->referencedTable->name);
        $this->assertSame(['id'], $keys[0]->referencedColumns);
        $this->assertSame('CASCADE', strtoupper((string) $keys[0]->onDelete));
        $this->assertNotSame('', $keys[0]->name);

        $this->assertSame([], $this->driver->getForeignKeys($this->table('dbs_customers')));
    }

    public function test_executes_select_with_bindings(): void
    {
        $result = $this->driver->executeQuery(
            'SELECT id, name, note FROM dbs_customers WHERE name = ? ORDER BY id',
            ['Ada'],
        );

        $this->assertTrue($result->hasResultSet());
        $this->assertSame(['id', 'name', 'note'], array_map(static fn ($column): string => $column->name, $result->columns));
        $this->assertCount(1, $result->rows);
        $this->assertSame(1, $result->rows[0][0]);
        $this->assertSame('Ada', $result->rows[0][1]);
        $this->assertNull($result->rows[0][2], 'NULL must stay NULL, not an empty string.');
        $this->assertFalse($result->truncated);
        $this->assertGreaterThanOrEqual(0, $result->executionTimeMs);
    }

    public function test_bindings_are_never_interpolated(): void
    {
        $result = $this->driver->executeQuery('SELECT COUNT(*) FROM dbs_customers WHERE name = ?', ["x' OR '1'='1"]);

        $this->assertSame(0, $this->firstInt($result));
    }

    public function test_result_rows_are_capped_and_flagged_as_truncated(): void
    {
        $result = $this->driver->executeQuery('SELECT id FROM dbs_customers ORDER BY id', [], new QueryOptions(maxRows: 2));

        $this->assertCount(2, $result->rows);
        $this->assertTrue($result->truncated);
        $this->assertSame([[1], [2]], $result->rows);
    }

    public function test_dml_reports_affected_rows(): void
    {
        $insert = $this->driver->executeQuery('INSERT INTO dbs_customers (name, email) VALUES (?, ?)', ['Linus', 'linus@example.test']);
        $this->assertFalse($insert->hasResultSet());
        $this->assertSame(1, $insert->affectedRows);

        $update = $this->driver->executeQuery('UPDATE dbs_customers SET note = ? WHERE id <= 2', ['vip']);
        $this->assertSame(2, $update->affectedRows);

        $delete = $this->driver->executeQuery('DELETE FROM dbs_customers WHERE name = ?', ['Linus']);
        $this->assertSame(1, $delete->affectedRows);
    }

    public function test_sql_errors_are_reported_and_the_connection_stays_usable(): void
    {
        try {
            $this->driver->executeQuery('SELECT * FROM dbs_missing_table');
            $this->fail('Expected a query error.');
        } catch (QueryExecutionException $exception) {
            $this->assertNotNull($exception->sqlState);
            $this->assertStringContainsStringIgnoringCase('dbs_missing_table', $exception->getMessage());
            $this->assertStringNotContainsString('SQLSTATE[', $exception->getMessage());
        }

        try {
            $this->driver->executeQuery('SELEKT 1');
            $this->fail('Expected a syntax error.');
        } catch (QueryExecutionException $exception) {
            $this->assertSame('query_failed', $exception->errorCode());
        }

        $this->assertSame(3, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM dbs_customers')));
    }

    public function test_constraint_violations_are_query_errors(): void
    {
        $this->expectException(QueryExecutionException::class);

        $this->driver->executeQuery('INSERT INTO dbs_customers (name, email) VALUES (?, ?)', ['Dup', 'ada@example.test']);
    }

    public function test_read_only_mode_blocks_writes_and_ddl_then_restores(): void
    {
        $readOnly = new QueryOptions(readOnly: true);

        $this->assertSame(3, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM dbs_customers', [], $readOnly)));

        foreach ([
            "UPDATE dbs_customers SET note = 'x'",
            "INSERT INTO dbs_customers (name, email) VALUES ('ro', 'ro@example.test')",
            'CREATE TABLE dbs_ro_attempt (id INT)',
        ] as $sql) {
            try {
                $this->driver->executeQuery($sql, [], $readOnly);
                $this->fail('Read-only mode allowed: '.$sql);
            } catch (QueryExecutionException) {
                // expected
            }
        }

        $this->assertSame(0, $this->firstInt($this->driver->executeQuery("SELECT COUNT(*) FROM dbs_customers WHERE note = 'x'")));
        $this->assertNotContains('dbs_ro_attempt', array_map(
            static fn (TableInfo $table): string => $table->name,
            $this->driver->getTables($this->fixtureDatabase(), $this->fixtureSchema()),
        ));

        // The session is writable again afterwards.
        $this->assertSame(1, $this->driver->executeQuery("UPDATE dbs_customers SET note = 'rw' WHERE id = 1")->affectedRows);
    }

    public function test_table_data_is_paginated_sorted_and_counted(): void
    {
        $page = $this->driver->getTableData(
            $this->table('dbs_customers'),
            new TableDataRequest(page: 2, perPage: 2, orderBy: [new SortClause('id', SortDirection::Descending)], columns: ['id', 'name'], withTotal: true),
        );

        $this->assertSame(['id', 'name'], array_map(static fn ($column): string => $column->name, $page->columns));
        $this->assertSame([[1, 'Ada']], $page->rows);
        $this->assertSame(3, $page->totalRows);
    }

    public function test_table_data_rejects_unknown_columns(): void
    {
        $this->expectException(QueryExecutionException::class);

        $this->driver->getTableData($this->table('dbs_customers'), new TableDataRequest(columns: ['id', 'name; DROP TABLE dbs_orders']));
    }

    public function test_binary_values_are_wrapped(): void
    {
        $result = $this->driver->executeQuery('SELECT payload FROM dbs_orders WHERE id = 1');

        $this->assertInstanceOf(BinaryValue::class, $result->rows[0][0]);
        $this->assertSame(4, $result->rows[0][0]->sizeBytes);

        $json = json_encode($result->rows);
        $this->assertIsString($json, 'Results must always be JSON-encodable.');
    }

    public function test_independent_connections_do_not_share_state(): void
    {
        $other = $this->makeDriver();
        $other->connect($this->config(['id' => 'profile:other']));

        try {
            $this->driver->executeQuery("UPDATE dbs_customers SET note = 'from-first' WHERE id = 1");
            $this->assertSame('from-first', $other->executeQuery('SELECT note FROM dbs_customers WHERE id = 1')->rows[0][0]);

            $other->disconnect();
            $this->assertTrue($this->driver->ping(), 'Closing one connection must not affect another.');
        } finally {
            $other->disconnect();
        }
    }

    public function test_user_transactions_commit_and_roll_back(): void
    {
        $driver = $this->driver;
        $this->assertFalse($driver->inTransaction());

        $driver->executeQuery('BEGIN');
        $this->assertTrue($driver->inTransaction());
        $driver->executeQuery("UPDATE dbs_customers SET note = 'tx' WHERE id = 1");
        $this->assertSame(1, $this->notes('tx'), 'Visible inside the transaction.');
        $driver->executeQuery('ROLLBACK');
        $this->assertFalse($driver->inTransaction());
        $this->assertSame(0, $this->notes('tx'));

        $driver->executeQuery('BEGIN');
        $driver->executeQuery("UPDATE dbs_customers SET note = 'kept' WHERE id <= 2");
        $driver->executeQuery('COMMIT');
        $this->assertFalse($driver->inTransaction());
        $this->assertSame(2, $this->notes('kept'));

        // A transaction left open is rolled back on request.
        $driver->executeQuery('BEGIN');
        $driver->executeQuery("UPDATE dbs_customers SET note = 'open' WHERE id = 3");
        $driver->rollBackTransaction();
        $this->assertFalse($driver->inTransaction());
        $this->assertSame(0, $this->notes('open'));
    }

    public function test_read_only_statements_cannot_open_a_transaction(): void
    {
        $readOnly = new QueryOptions(readOnly: true);

        try {
            $this->driver->executeQuery($this->readWriteTransactionStatement(), [], $readOnly);
        } catch (QueryExecutionException) {
            // Refusing it is fine too.
        }

        $this->assertFalse($this->driver->inTransaction());

        try {
            $this->driver->executeQuery("UPDATE dbs_customers SET note = 'escaped'", [], $readOnly);
            $this->fail('A read-only statement wrote after a read-write transaction statement.');
        } catch (QueryExecutionException) {
            // expected
        }

        $this->assertSame(0, $this->notes('escaped'));
    }

    public function test_statement_timeout_is_enforced(): void
    {
        $started = microtime(true);

        try {
            $this->driver->executeQuery($this->slowStatement(), [], new QueryOptions(timeoutSeconds: 1));
            $this->fail('Expected the statement to time out.');
        } catch (QueryTimeoutException $exception) {
            $this->assertSame('query_timeout', $exception->errorCode());
        }

        $this->assertLessThan(4.5, microtime(true) - $started);
        $this->assertSame(1, $this->firstInt($this->driver->executeQuery('SELECT 1')), 'The connection stays usable after a timeout.');
    }

    /**
     * Names of the dbs_customers rows matching a filter and/or search, by id.
     *
     * @return list<string>
     */
    private function customerNames(?RowFilter $filter = null, ?string $search = null): array
    {
        $page = $this->driver->getTableData($this->table('dbs_customers'), new TableDataRequest(
            orderBy: [new SortClause('id')],
            columns: ['name'],
            filter: $filter,
            search: $search,
        ), new QueryOptions(readOnly: true));

        return array_map(static fn (array $row): string => is_string($row[0]) ? $row[0] : '', $page->rows);
    }

    private static function where(string $column, FilterOperator $operator, ?string $value = null): RowFilter
    {
        return new RowFilter([new FilterCondition($column, $operator, $value)]);
    }

    public function test_table_data_is_filtered_with_bound_values(): void
    {
        $this->assertSame(['Grace', 'Edsger'], $this->customerNames(self::where('id', FilterOperator::GreaterThan, '1')));
        $this->assertSame(['Ada'], $this->customerNames(self::where('id', FilterOperator::LessOrEqual, '1')));
        $this->assertSame(['Grace'], $this->customerNames(self::where('name', FilterOperator::Equals, 'Grace')));
        $this->assertSame(['Ada', 'Edsger'], $this->customerNames(self::where('name', FilterOperator::NotEquals, 'Grace')));
        $this->assertSame(['Ada', 'Grace'], $this->customerNames(self::where('name', FilterOperator::Contains, 'A')), 'Contains ignores case.');
        $this->assertSame(['Edsger'], $this->customerNames(self::where('name', FilterOperator::NotContains, 'a')));
        $this->assertSame(['Grace'], $this->customerNames(self::where('email', FilterOperator::StartsWith, 'gr')));
        $this->assertSame(['Ada', 'Grace', 'Edsger'], $this->customerNames(self::where('email', FilterOperator::EndsWith, '.test')));
        $this->assertSame(['Ada', 'Grace', 'Edsger'], $this->customerNames(self::where('note', FilterOperator::IsNull)));
        $this->assertSame([], $this->customerNames(self::where('note', FilterOperator::IsNotNull)));
        $this->assertSame(['Grace', 'Edsger'], $this->customerNames(new RowFilter([
            new FilterCondition('name', FilterOperator::Equals, 'Grace'),
            new FilterCondition('name', FilterOperator::Equals, 'Edsger'),
        ], matchAll: false)));
        $this->assertSame(['Grace'], $this->customerNames(new RowFilter([
            new FilterCondition('id', FilterOperator::GreaterThan, '1'),
            new FilterCondition('name', FilterOperator::Contains, 'a'),
        ])));

        // Values are data, never SQL.
        $this->assertSame([], $this->customerNames(self::where('name', FilterOperator::Equals, "x' OR '1'='1")));
        $this->assertSame(3, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM dbs_customers')), 'Nothing was changed.');
    }

    public function test_like_wildcards_in_filters_and_search_are_literal(): void
    {
        $this->driver->executeQuery('INSERT INTO dbs_customers (name, email, note) VALUES (?, ?, ?)', ['50%_off', 'promo@example.test', '']);

        $this->assertSame(['50%_off'], $this->customerNames(self::where('name', FilterOperator::Contains, '%')));
        $this->assertSame(['50%_off'], $this->customerNames(self::where('name', FilterOperator::Contains, '_')));
        $this->assertSame(['50%_off'], $this->customerNames(null, '%_'));
        $this->assertSame([], $this->customerNames(self::where('name', FilterOperator::StartsWith, '_')));
        $this->assertSame(['50%_off'], $this->customerNames(self::where('note', FilterOperator::IsEmpty)));
        $this->assertSame([], $this->customerNames(self::where('note', FilterOperator::IsNotEmpty)));
        $this->assertSame(['Grace'], $this->customerNames(null, 'GRACE@'), 'The search looks in every column and ignores case.');
        $this->assertSame(['Ada'], $this->customerNames(new RowFilter([new FilterCondition('id', FilterOperator::LessThan, '3')]), 'ada'));
    }

    public function test_table_data_pages_report_whether_more_rows_follow(): void
    {
        $request = static fn (int $page): TableDataRequest => new TableDataRequest(page: $page, perPage: 2, orderBy: [new SortClause('id')], columns: ['id'], withTotal: true);

        $first = $this->driver->getTableData($this->table('dbs_customers'), $request(1));
        $this->assertSame([[1], [2]], $first->rows);
        $this->assertTrue($first->truncated, 'A third row follows.');

        $last = $this->driver->getTableData($this->table('dbs_customers'), $request(2));
        $this->assertSame([[3]], $last->rows);
        $this->assertFalse($last->truncated);

        $filtered = $this->driver->getTableData($this->table('dbs_customers'), new TableDataRequest(
            perPage: 1,
            columns: ['id'],
            withTotal: true,
            filter: self::where('id', FilterOperator::GreaterThan, '1'),
        ));
        $this->assertSame(2, $filtered->totalRows, 'The count uses the same filter.');
    }

    public function test_table_data_rejects_unknown_filter_columns(): void
    {
        $this->expectException(QueryExecutionException::class);

        $this->customerNames(self::where('nope; DROP TABLE dbs_orders', FilterOperator::IsNull));
    }

    private function editor(): RecordEditorInterface
    {
        $this->assertTrue($this->driver->capabilities()->supports(DriverFeature::RecordEditing));
        $this->assertInstanceOf(RecordEditorInterface::class, $this->driver);

        return $this->driver;
    }

    private function apply(RowChange $change): ?int
    {
        $statement = $this->editor()->rowChangeStatement($this->table('dbs_customers'), $change);

        return $statement->affectedRows($this->driver->executeQuery($statement->sql, $statement->bindings));
    }

    public function test_row_changes_insert_update_and_delete_one_row(): void
    {
        $editor = $this->editor();
        $editor->beginTransaction();
        $this->assertSame(1, $this->apply(RowChange::insert(['name' => "O'Neil", 'email' => 'oneil@example.test', 'note' => ''])));
        $this->assertSame(1, $this->apply(RowChange::update(['id' => 2], ['note' => 'it\'s "x"; --', 'name' => 'Grace H.'])));
        $this->assertSame(1, $this->apply(RowChange::delete(['id' => 3])));
        $editor->commitTransaction();

        $rows = $this->driver->executeQuery('SELECT id, name, note FROM dbs_customers ORDER BY id')->rows;
        $this->assertSame([1, 'Ada', null], $rows[0]);
        $this->assertSame([2, 'Grace H.', 'it\'s "x"; --'], $rows[1]);
        $this->assertSame(["O'Neil", ''], array_slice($rows[2], 1), 'An empty string stays an empty string.');
        $this->assertCount(3, $rows);

        // An UPDATE that changes nothing, and the key count used to tell it from a missing row.
        $this->assertSame(1, $editor->countRowsWithKey($this->table('dbs_customers'), ['id' => 2], new QueryOptions));
        $this->assertSame(0, $editor->countRowsWithKey($this->table('dbs_customers'), ['id' => 999], new QueryOptions));
        $this->assertSame(0, $this->apply(RowChange::delete(['id' => 999])));
    }

    public function test_row_changes_roll_back_together(): void
    {
        $editor = $this->editor();
        $editor->beginTransaction();
        $this->apply(RowChange::update(['id' => 1], ['note' => 'gone']));
        $this->apply(RowChange::delete(['id' => 2]));
        $this->assertTrue($this->driver->inTransaction());
        $this->driver->rollBackTransaction();

        $this->assertSame(0, $this->notes('gone'));
        $this->assertSame(3, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM dbs_customers')));
        $this->assertFalse($this->driver->inTransaction());
    }

    public function test_row_change_preview_writes_values_as_literals(): void
    {
        $preview = $this->editor()->rowChangePreview($this->table('dbs_customers'), RowChange::update(['id' => 2], ['note' => "it's", 'name' => 'G']));

        $this->assertStringStartsWith('UPDATE ', $preview);
        $this->assertStringContainsString($this->driver->quoteIdentifier('note'), $preview);
        $this->assertMatchesRegularExpression("/'it(''|\\\\')s'/", $preview);
        $this->assertStringEndsWith('= 2;', $preview);

        $defaults = $this->editor()->rowChangePreview($this->table('dbs_customers'), RowChange::insert([]));
        $this->assertMatchesRegularExpression('/^INSERT INTO .+ (DEFAULT VALUES|\(\) VALUES \(\));$/', $defaults);
        $this->assertSame(3, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM dbs_customers')), 'A preview runs nothing.');
    }

    // ---------------------------------------------------------------- table designer

    /**
     * Whether a failed plan leaves nothing behind (DDL inside a transaction).
     */
    protected function transactionalDdl(): bool
    {
        return true;
    }

    /**
     * An integer type the engine accepts for a new auto-increment key.
     */
    abstract protected function integerType(): string;

    /**
     * The type of dbs_customers.email widened (a change of type). Not dbs_customers.name:
     * PostgreSQL refuses type changes of columns a view uses.
     */
    protected function widenedEmailType(string $current): string
    {
        return str_replace('190', '191', $current); // 191: still within MariaDB 10.1's 767-byte utf8mb4 key limit
    }

    protected function schemaEditor(): SchemaEditorInterface
    {
        $this->assertTrue($this->driver->capabilities()->supports(DriverFeature::SchemaEditing));
        $this->assertInstanceOf(SchemaEditorInterface::class, $this->driver);

        return $this->driver;
    }

    protected function definition(string $table): TableDefinition
    {
        $definition = $this->schemaEditor()->readTableDefinition($this->table($table));
        $this->assertNotNull($definition, "{$table} was not read.");

        return $definition;
    }

    /**
     * Plan the edited definition against the live one and run it.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $edit
     */
    protected function changeTable(string $table, callable $edit): SchemaChangePlan
    {
        $current = $this->definition($table);
        $desired = TableDefinition::fromArray($edit($current->toArray()), $current->table);
        $plan = $this->schemaEditor()->planTableChange($current, $desired);
        $result = $this->schemaEditor()->applySchemaPlan($plan, new QueryOptions);
        $this->assertTrue($result->succeeded, (string) $result->message."\n".implode("\n", $plan->statements));

        return $plan;
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    protected static function columnIndex(array $definition, string $name): int
    {
        foreach ($definition['columns'] as $index => $column) {
            if ($column['name'] === $name) {
                return $index;
            }
        }

        self::fail("No column {$name}.");
    }

    public function test_reads_a_table_definition_with_a_stable_version(): void
    {
        $definition = $this->definition('dbs_customers');

        $this->assertSame(['id', 'name', 'email', 'created_at', 'note'], array_map(static fn ($c) => $c->name, $definition->columns));
        $this->assertSame(['id'], $definition->primaryKey);
        $this->assertTrue($definition->column('id')?->autoIncrement);
        $this->assertFalse($definition->column('name')?->nullable);
        $this->assertTrue($definition->column('note')?->nullable);
        $unique = array_values(array_filter($definition->indexes, static fn ($i) => $i->columns === ['email']));
        $this->assertCount(1, $unique);
        $this->assertTrue($unique[0]->unique());
        $this->assertSame($definition->version(), $this->definition('dbs_customers')->version());

        $orders = $this->definition('dbs_orders');
        $this->assertCount(1, $orders->foreignKeys);
        $this->assertSame(['customer_id'], $orders->foreignKeys[0]->columns);
        $this->assertSame('dbs_customers', $orders->foreignKeys[0]->referencedTable);
        $this->assertSame('CASCADE', strtoupper((string) $orders->foreignKeys[0]->onDelete));
        $this->assertNull($this->schemaEditor()->readTableDefinition($this->table('dbs_missing')));
    }

    public function test_unchanged_definition_plans_nothing(): void
    {
        $definition = $this->definition('dbs_customers');

        $this->assertTrue($this->schemaEditor()->planTableChange($definition, $definition)->isEmpty());
        $orders = $this->definition('dbs_orders');
        $this->assertTrue($this->schemaEditor()->planTableChange($orders, $orders)->isEmpty());
    }

    public function test_add_rename_retype_column_and_data_survives(): void
    {
        $this->driver->executeQuery("UPDATE dbs_customers SET note = 'keep me' WHERE name = 'Grace'");

        $this->changeTable('dbs_customers', function (array $d): array {
            $d['columns'][self::columnIndex($d, 'note')]['name'] = 'remark';
            $email = self::columnIndex($d, 'email');
            $d['columns'][$email]['type'] = $this->widenedEmailType($d['columns'][$email]['type']);
            $d['columns'][] = ['name' => 'score', 'originalName' => null, 'type' => $this->integerType(), 'nullable' => true, 'default' => ['kind' => 'none', 'value' => null]];

            return $d;
        });

        $after = $this->definition('dbs_customers');
        $this->assertSame(['id', 'name', 'email', 'created_at', 'remark', 'score'], array_map(static fn ($c) => $c->name, $after->columns));
        $this->assertStringContainsString('191', (string) $after->column('email')?->type);
        $this->assertSame(
            [['Grace', 'keep me', null]],
            $this->driver->executeQuery('SELECT name, remark, score FROM dbs_customers WHERE remark IS NOT NULL')->rows,
        );
        $this->assertSame(3, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM dbs_customers')));
    }

    public function test_add_and_drop_index_and_foreign_key(): void
    {
        $this->changeTable('dbs_orders', function (array $d): array {
            $d['foreignKeys'] = [];
            $d['indexes'][] = ['name' => 'dbs_orders_pair_idx', 'originalName' => null, 'columns' => ['customer_id', 'total'], 'kind' => 'unique'];

            return $d;
        });

        $after = $this->definition('dbs_orders');
        $this->assertSame([], $after->foreignKeys);
        $pair = array_values(array_filter($after->indexes, static fn ($i) => $i->columns === ['customer_id', 'total']));
        $this->assertCount(1, $pair);
        $this->assertTrue($pair[0]->unique());

        $this->changeTable('dbs_orders', function (array $d): array {
            $d['indexes'] = array_values(array_filter($d['indexes'], static fn (array $i): bool => $i['columns'] !== ['customer_id', 'total']));
            $d['foreignKeys'][] = [
                'name' => 'dbs_orders_customer_fk2', 'originalName' => null, 'columns' => ['customer_id'],
                'referencedSchema' => $this->fixtureSchema(), 'referencedTable' => 'dbs_customers', 'referencedColumns' => ['id'],
                'onUpdate' => null, 'onDelete' => 'RESTRICT',
            ];

            return $d;
        });

        $after = $this->definition('dbs_orders');
        $this->assertCount(1, $after->foreignKeys);
        $this->assertSame('RESTRICT', strtoupper((string) $after->foreignKeys[0]->onDelete));
        $this->assertSame([], array_values(array_filter($after->indexes, static fn ($i) => $i->columns === ['customer_id', 'total'])));
        $this->assertSame(1, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM dbs_orders')));
    }

    public function test_create_rename_and_drop_a_table_with_hostile_names(): void
    {
        $name = "it \"q`'x; \u{00FC}";
        $column = "c \"o`'l";
        $key = 'userId "k';
        $reference = $this->table($name);
        $desired = TableDefinition::fromArray([
            'name' => $name,
            'columns' => [
                ['name' => $key, 'type' => $this->integerType(), 'nullable' => false, 'autoIncrement' => true, 'default' => ['kind' => 'none', 'value' => null]],
                ['name' => $column, 'type' => 'varchar(50)', 'nullable' => true, 'default' => ['kind' => 'literal', 'value' => "it's -- \"x\""]],
            ],
            'primaryKey' => [$key],
            'indexes' => [['name' => "ix \"q`'", 'columns' => [$column], 'kind' => 'index']],
        ], $reference);

        $plan = $this->schemaEditor()->planTableChange(null, $desired);
        $this->assertTrue($this->schemaEditor()->applySchemaPlan($plan, new QueryOptions)->succeeded, implode("\n", $plan->statements));

        $read = $this->definition($name);
        $this->assertSame([$key, $column], array_map(static fn ($c) => $c->name, $read->columns));
        $this->assertSame([$key], $read->primaryKey);
        // What the designer reads must save back unchanged.
        $this->assertSame([], $this->schemaEditor()->planTableChange($read, $read)->statements);
        $this->assertSame("it's -- \"x\"", $read->column($column)?->default->value);
        $this->assertSame([[$column]], array_map(static fn ($i) => $i->columns, $read->indexes));

        $this->driver->executeQuery('INSERT INTO '.$this->driver->quoteIdentifier($name).' ('.$this->driver->quoteIdentifier($column).') VALUES (NULL)');

        $renamed = $name.' 2';
        $plan = $this->schemaEditor()->planTableAction($reference, TableAction::Rename, $renamed, false);
        $this->assertTrue($this->schemaEditor()->applySchemaPlan($plan, new QueryOptions)->succeeded, implode("\n", $plan->statements));
        $this->assertNull($this->schemaEditor()->readTableDefinition($reference));

        $plan = $this->schemaEditor()->planTableAction($this->table($renamed), TableAction::Truncate, null, false);
        $this->assertTrue($plan->destructive());
        $this->assertTrue($this->schemaEditor()->applySchemaPlan($plan, new QueryOptions)->succeeded);
        $this->assertSame(0, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM '.$this->driver->quoteIdentifier($renamed))));

        $plan = $this->schemaEditor()->planTableAction($this->table($renamed), TableAction::Drop, null, false);
        $this->assertTrue($this->schemaEditor()->applySchemaPlan($plan, new QueryOptions)->succeeded);
        $this->assertNull($this->schemaEditor()->readTableDefinition($this->table($renamed)));
    }

    public function test_failed_plan_reports_failed_index(): void
    {
        $plan = new SchemaChangePlan(
            ['CREATE INDEX dbs_tmp_idx ON dbs_customers (name)', 'DROP TABLE dbs_missing_table_x'],
            [],
            $this->transactionalDdl(),
        );

        $result = $this->schemaEditor()->applySchemaPlan($plan, new QueryOptions);

        $this->assertFalse($result->succeeded);
        $this->assertSame(1, $result->failedIndex);
        $this->assertNotNull($result->message);
        $indexes = array_map(static fn ($i) => $i->name, $this->definition('dbs_customers')->indexes);

        if ($this->transactionalDdl()) {
            $this->assertSame([], $result->applied);
            $this->assertNotContains('dbs_tmp_idx', $indexes, 'The whole plan was rolled back.');
        } else {
            $this->assertSame(['CREATE INDEX dbs_tmp_idx ON dbs_customers (name)'], $result->applied);
            $this->assertContains('dbs_tmp_idx', $indexes);
        }

        $this->assertFalse($this->driver->inTransaction());
    }

    public function test_referencing_foreign_keys_lists_incoming(): void
    {
        $incoming = $this->schemaEditor()->referencingForeignKeys($this->table('dbs_customers'));

        $this->assertCount(1, $incoming);
        $this->assertSame('dbs_orders', $incoming[0]->source->name);
        $this->assertSame(['id'], $incoming[0]->referencedColumns);
        $this->assertSame([], $this->schemaEditor()->referencingForeignKeys($this->table('dbs_orders')));
    }

    public function test_schema_editor_info_lists_types(): void
    {
        $info = $this->schemaEditor()->schemaEditorInfo();

        $this->assertNotEmpty($info['types']);
        $this->assertContains('CASCADE', $info['referentialActions']);
    }
}
