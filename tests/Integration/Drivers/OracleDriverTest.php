<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\BinaryValue;
use App\Data\Database\Query\FilterCondition;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\QueryResult;
use App\Data\Database\Query\RowFilter;
use App\Data\Database\Query\SortClause;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Database\Records\RowChange;
use App\Drivers\Oracle\OracleDriver;
use App\Drivers\Oracle\OracleStatementKind;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\FilterOperator;
use App\Enums\SortDirection;
use App\Exceptions\Database\AuthenticationFailedException;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\QueryExecutionException;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * OracleDriver against the Oracle server configured as DB_IT_ORACLE_* (.env.testing):
 * HOST, PORT, SERVICE, USERNAME, PASSWORD. Needs pdo_oci and the Instant Client.
 *
 * Written without an Oracle server to run it on (Phase 8C): it is skipped until one is
 * configured. It does not extend DriverIntegrationTestCase: that contract uses fixed
 * lower-case table names (dbs_*), a scratch database per run and autocommit, none of
 * which fit Oracle (one schema, upper-case names, COMMIT). The same checks are made
 * here the Oracle way, on tables named DBSTUDIO_IT_<run>_* in the login's own schema,
 * created by this test and dropped by it, and nothing else.
 */
#[Group('integration')]
class OracleDriverTest extends TestCase
{
    public const SKIP = 'Oracle test server not configured: set DB_IT_ORACLE_* in .env.testing.';

    private const NAME_GUARD = '/^DBSTUDIO_IT_[0-9A-F]{6}_[A-Z]+$/';

    private OracleDriver $driver;

    private string $run = '';

    /** @var array<string, string> Objects this run created: name → type, in creation order. */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(); // skips when not configured
        $this->run = strtoupper(bin2hex(random_bytes(3)));

        $this->driver = new OracleDriver;
        $this->driver->connect($this->config());
        $this->createFixture();
    }

    protected function tearDown(): void
    {
        if (isset($this->driver) && $this->driver->isConnected()) {
            $this->dropFixture();
            $this->driver->disconnect();
        }

        parent::tearDown();
    }

    private static function env(string $key): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        return is_string($value) ? $value : '';
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function config(array $overrides = []): ConnectionConfig
    {
        if (self::env('DB_IT_ORACLE_HOST') === '' || self::env('DB_IT_ORACLE_USERNAME') === '' || ! extension_loaded('pdo_oci')) {
            $this->markTestSkipped(self::SKIP);
        }

        return new ConnectionConfig(
            id: 'profile:it',
            type: DatabaseType::Oracle,
            host: is_string($overrides['host'] ?? null) ? $overrides['host'] : self::env('DB_IT_ORACLE_HOST'),
            port: is_int($overrides['port'] ?? null) ? $overrides['port'] : (int) (self::env('DB_IT_ORACLE_PORT') ?: 1521),
            username: is_string($overrides['username'] ?? null) ? $overrides['username'] : self::env('DB_IT_ORACLE_USERNAME'),
            password: is_string($overrides['password'] ?? null) ? $overrides['password'] : self::env('DB_IT_ORACLE_PASSWORD'),
            database: is_string($overrides['database'] ?? null) ? $overrides['database'] : self::env('DB_IT_ORACLE_SERVICE'),
            connectTimeoutSeconds: 5,
            queryTimeoutSeconds: 10,
        );
    }

    /** A fixture object's name: DBSTUDIO_IT_<run>_<SUFFIX>. */
    private function objectName(string $suffix): string
    {
        $name = 'DBSTUDIO_IT_'.$this->run.'_'.$suffix;

        if (preg_match(self::NAME_GUARD, $name) !== 1) {
            throw new LogicException('Not a fixture name: '.$name);
        }

        return $name;
    }

    private function table(string $suffix): TableReference
    {
        return new TableReference($this->objectName($suffix));
    }

    /** Runs fixture DDL and remembers the object so tearDown drops it (and nothing else). */
    private function create(string $type, string $suffix, string $ddl): void
    {
        $this->driver->executeQuery($ddl);
        $this->created[$this->objectName($suffix)] = $type;
    }

    private function createFixture(): void
    {
        $cust = $this->objectName('CUST');
        $this->create('TABLE', 'CUST', "CREATE TABLE {$cust} (
            id NUMBER(19) PRIMARY KEY,
            name VARCHAR2(100 CHAR) NOT NULL,
            email VARCHAR2(190 CHAR) NOT NULL UNIQUE,
            born DATE,
            note VARCHAR2(400 CHAR),
            doc CLOB,
            photo BLOB
        )");
        $ord = $this->objectName('ORD');
        $this->create('TABLE', 'ORD', "CREATE TABLE {$ord} (
            id NUMBER(10) GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
            cust_id NUMBER(19) NOT NULL REFERENCES {$cust} (id) ON DELETE CASCADE,
            total NUMBER(10,2) NOT NULL
        )");
        $this->create('INDEX', 'ORDTOTAL', 'CREATE INDEX '.$this->objectName('ORDTOTAL')." ON {$ord} (total)");
        $this->create('VIEW', 'BIG', 'CREATE VIEW '.$this->objectName('BIG')." AS SELECT id, name FROM {$cust} WHERE id > 1");

        $this->driver->executeQuery("INSERT INTO {$cust} (id, name, email, born) VALUES (1, 'Ada', 'ada@example.test', DATE '1815-12-10')");
        $this->driver->executeQuery("INSERT INTO {$cust} (id, name, email) VALUES (2, 'Grace', 'grace@example.test')");
        $this->driver->executeQuery("INSERT INTO {$cust} (id, name, email) VALUES (9223372036854775806, 'Edsger', 'edsger@example.test')");
        $this->driver->executeQuery("INSERT INTO {$ord} (cust_id, total) VALUES (1, 10.5)");
        $this->driver->executeQuery('COMMIT');
    }

    private function dropFixture(): void
    {
        try {
            $this->driver->rollBackTransaction();
        } catch (QueryExecutionException) {
            // The drops below still run.
        }

        foreach (array_reverse($this->created, true) as $name => $type) {
            if (preg_match(self::NAME_GUARD, $name) !== 1 || ! in_array($type, ['TABLE', 'VIEW', 'INDEX', 'PROCEDURE'], true)) {
                continue;
            }

            try {
                $this->driver->executeQuery(sprintf('DROP %s %s%s', $type, $name, $type === 'TABLE' ? ' CASCADE CONSTRAINTS PURGE' : ''));
            } catch (QueryExecutionException) {
                // Dropped with its table already (index), or never created.
            }
        }
    }

    /**
     * @param  list<scalar|null>  $bindings
     */
    private function rowCountOf(string $sql, array $bindings = []): int
    {
        $value = $this->driver->executeQuery($sql, $bindings)->rows[0][0] ?? null;
        $this->assertIsNumeric($value);

        return (int) $value;
    }

    private static function intOf(QueryResult $result): int
    {
        $value = $result->rows[0][0] ?? null;
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private function second(): OracleDriver
    {
        $other = new OracleDriver;
        $other->connect($this->config());

        return $other;
    }

    // ---------------------------------------------------------------- connection

    public function test_connects_and_passes_the_version_gate(): void
    {
        $this->assertTrue($this->driver->ping());
        $this->assertStringStartsWith('Oracle Database ', (string) $this->driver->serverVersion());
        OracleDriver::ensureVersion(substr((string) $this->driver->serverVersion(), strlen('Oracle Database ')));
        $this->assertTrue($this->driver->testConnection()->success);
    }

    public function test_disconnect_and_reconnect(): void
    {
        $this->driver->disconnect();
        $this->assertFalse($this->driver->isConnected());

        $this->driver->connect($this->config());
        $this->assertTrue($this->driver->ping());
    }

    public function test_wrong_password_is_an_authentication_error_without_the_password(): void
    {
        try {
            (new OracleDriver)->connect($this->config(['password' => 'definitely-wrong-'.bin2hex(random_bytes(4))]));
            $this->fail('Expected authentication to fail.');
        } catch (AuthenticationFailedException $exception) {
            $this->assertStringNotContainsString('definitely-wrong', $exception->getMessage());
        }
    }

    public function test_unknown_service_fails_to_connect(): void
    {
        $this->expectException(ConnectionFailedException::class);
        $this->expectExceptionMessage('The Oracle listener does not know this service or SID.');

        (new OracleDriver)->connect($this->config(['database' => 'DBSTUDIO_IT_NO_SUCH_SERVICE']));
    }

    public function test_closed_port_fails_fast(): void
    {
        $started = microtime(true);

        try {
            (new OracleDriver)->connect($this->config(['port' => 1]));
            $this->fail('Expected the connection to be refused.');
        } catch (ConnectionFailedException) {
            $this->assertLessThan(6, microtime(true) - $started);
        }
    }

    // ---------------------------------------------------------------- metadata

    public function test_lists_the_fixture_objects_with_their_kinds(): void
    {
        $user = strtoupper(self::env('DB_IT_ORACLE_USERNAME'));
        $this->assertContains($user, array_map(static fn ($schema): string => $schema->name, $this->driver->getSchemas('')));

        $kinds = [];

        foreach ($this->driver->getTables('', null) as $table) {
            $kinds[$table->name] = $table->kind;
        }

        $this->assertSame(DatabaseObjectType::Table, $kinds[$this->objectName('CUST')] ?? null);
        $this->assertSame(DatabaseObjectType::View, $kinds[$this->objectName('BIG')] ?? null);
    }

    public function test_reads_columns_indexes_and_foreign_keys(): void
    {
        $columns = [];

        foreach ($this->driver->getColumns($this->table('CUST')) as $column) {
            $columns[$column->name] = $column;
        }

        $this->assertSame('NUMBER(19)', $columns['ID']->dataType);
        $this->assertTrue($columns['ID']->primaryKey);
        $this->assertSame('VARCHAR2(100 CHAR)', $columns['NAME']->dataType);
        $this->assertFalse($columns['NAME']->nullable);
        $this->assertSame('CLOB', $columns['DOC']->dataType);

        $identity = array_values(array_filter($this->driver->getColumns($this->table('ORD')), static fn ($column): bool => $column->name === 'ID'))[0];
        $this->assertTrue($identity->autoIncrement);

        $indexes = array_column(array_map(static fn ($index): array => ['name' => $index->name, 'columns' => $index->columns], $this->driver->getIndexes($this->table('ORD'))), 'columns', 'name');
        $this->assertSame(['TOTAL'], $indexes[$this->objectName('ORDTOTAL')] ?? null);

        $keys = $this->driver->getForeignKeys($this->table('ORD'));
        $this->assertCount(1, $keys);
        $this->assertSame(['CUST_ID'], $keys[0]->columns);
        $this->assertSame($this->objectName('CUST'), $keys[0]->referencedTable->name);
        $this->assertSame('CASCADE', $keys[0]->onDelete);
    }

    // ---------------------------------------------------------------- queries

    public function test_selects_with_bindings_never_interpolated(): void
    {
        $cust = $this->objectName('CUST');
        $result = $this->driver->executeQuery("SELECT name FROM {$cust} WHERE id = ? OR name = ?", [2, "x' OR '1'='1"]);

        $this->assertSame([['Grace']], $result->rows);
    }

    public function test_errors_are_reported_and_the_connection_stays_usable(): void
    {
        try {
            $this->driver->executeQuery('SELECT * FROM '.$this->objectName('MISSING'));
            $this->fail('Expected ORA-00942.');
        } catch (QueryExecutionException $exception) {
            $this->assertStringContainsString('ORA-00942', $exception->getMessage());
            $this->assertStringNotContainsString('pdo_oci', $exception->getMessage());
        }

        $this->assertSame(1, $this->rowCountOf('SELECT 1 FROM dual'));
    }

    public function test_read_only_mode_runs_select_only_and_changes_nothing(): void
    {
        $cust = $this->objectName('CUST');
        $readOnly = new QueryOptions(readOnly: true);

        $this->assertSame(3, self::intOf($this->driver->executeQuery("SELECT COUNT(*) FROM {$cust}", [], $readOnly)));

        foreach (["UPDATE {$cust} SET note = 'ro'", 'BEGIN NULL; END;', 'COMMIT', "CREATE TABLE {$cust}X (a NUMBER)"] as $sql) {
            try {
                $this->driver->executeQuery($sql, [], $readOnly);
                $this->fail('Ran in read-only mode: '.$sql);
            } catch (QueryExecutionException $exception) {
                $this->assertSame(OracleStatementKind::READ_ONLY_REFUSAL, $exception->getMessage());
            }
        }

        $this->assertSame(0, $this->rowCountOf("SELECT COUNT(*) FROM {$cust} WHERE note = 'ro'"));
        $this->assertFalse($this->driver->inTransaction(), 'The read-only transaction was ended.');
    }

    // ---------------------------------------------------------------- the COMMIT model

    public function test_changes_are_invisible_to_others_until_commit(): void
    {
        $cust = $this->objectName('CUST');
        $other = $this->second();

        try {
            $this->assertFalse($this->driver->inTransaction());
            $this->driver->executeQuery("UPDATE {$cust} SET note = 'pending' WHERE id = 1");
            $this->assertTrue($this->driver->inTransaction(), 'A change opens a transaction (autocommit is off).');
            $this->assertSame(0, self::intOf($other->executeQuery("SELECT COUNT(*) FROM {$cust} WHERE note = 'pending'")), 'Not committed: another session cannot see it.');

            $this->driver->executeQuery('COMMIT');
            $this->assertFalse($this->driver->inTransaction());
            $this->assertSame(1, self::intOf($other->executeQuery("SELECT COUNT(*) FROM {$cust} WHERE note = 'pending'")));
        } finally {
            $other->disconnect();
        }
    }

    public function test_a_change_left_open_is_rolled_back(): void
    {
        $cust = $this->objectName('CUST');
        $this->driver->executeQuery("UPDATE {$cust} SET note = 'open' WHERE id = 2");
        $this->driver->rollBackTransaction();

        $this->assertFalse($this->driver->inTransaction());
        $this->assertSame(0, $this->rowCountOf("SELECT COUNT(*) FROM {$cust} WHERE note = 'open'"));
    }

    public function test_ddl_after_a_change_commits_it_and_says_so(): void
    {
        $cust = $this->objectName('CUST');
        $this->driver->executeQuery("UPDATE {$cust} SET note = 'by ddl' WHERE id = 1");

        $tmp = $this->objectName('TMP');
        $result = $this->driver->executeQuery("CREATE TABLE {$tmp} (a NUMBER)");
        $this->created[$tmp] = 'TABLE';

        $this->assertContains(OracleDriver::DDL_COMMITTED_NOTE, $result->messages);
        $this->driver->rollBackTransaction();
        $this->assertSame(1, $this->rowCountOf("SELECT COUNT(*) FROM {$cust} WHERE note = 'by ddl'"), 'The DDL committed the change.');
    }

    public function test_a_pl_sql_compile_error_is_a_failure_listing_all_errors(): void
    {
        $proc = $this->objectName('PROC');

        try {
            $this->driver->executeQuery("CREATE OR REPLACE PROCEDURE {$proc} AS BEGIN no_such_thing; END;");
            $this->fail('Expected a compilation failure.');
        } catch (QueryExecutionException $exception) {
            $this->assertStringContainsString('compilation errors', $exception->getMessage());
            $this->assertMatchesRegularExpression('/\d+:\d+ PLS-\d+/', $exception->getMessage());
        } finally {
            $this->created[$proc] = 'PROCEDURE';
        }
    }

    // ---------------------------------------------------------------- the data grid

    public function test_table_data_is_paged_sorted_filtered_and_counted(): void
    {
        $page = $this->driver->getTableData($this->table('CUST'), new TableDataRequest(page: 1, perPage: 2, orderBy: [new SortClause('NAME', SortDirection::Descending)], withTotal: true));

        $this->assertSame(['Grace', 'Edsger'], array_column($page->rows, 1));
        $this->assertTrue($page->truncated);
        $this->assertSame(3, $page->totalRows);

        $filtered = $this->driver->getTableData($this->table('CUST'), new TableDataRequest(filter: new RowFilter([new FilterCondition('NAME', FilterOperator::StartsWith, 'g')]), search: 'GRACE'));
        $this->assertCount(1, $filtered->rows, 'Matches ignore case.');

        $wildcards = $this->driver->getTableData($this->table('CUST'), new TableDataRequest(search: '%'));
        $this->assertCount(0, $wildcards->rows, 'A % in the search is literal.');

        $empty = $this->driver->getTableData($this->table('CUST'), new TableDataRequest(filter: new RowFilter([new FilterCondition('NOTE', FilterOperator::IsEmpty)])));
        $this->assertCount(3, $empty->rows, 'Empty is NULL on Oracle.');
    }

    public function test_dates_read_as_iso_text(): void
    {
        $cust = $this->objectName('CUST');

        $this->assertSame('1815-12-10 00:00:00', $this->driver->executeQuery("SELECT born FROM {$cust} WHERE id = 1")->rows[0][0]);
    }

    public function test_lobs_read_as_text_and_binary(): void
    {
        $cust = $this->objectName('CUST');
        $this->driver->executeQuery("UPDATE {$cust} SET doc = TO_CLOB('héllo'), photo = HEXTORAW('DEADBEEF') WHERE id = 1");

        $row = $this->driver->executeQuery("SELECT doc, photo FROM {$cust} WHERE id = 1")->rows[0];
        $this->assertSame('héllo', $row[0]);
        $this->assertInstanceOf(BinaryValue::class, $row[1]);
        $this->assertSame(4, $row[1]->sizeBytes);
        $this->driver->rollBackTransaction();
    }

    public function test_an_empty_string_reads_back_as_null(): void
    {
        $cust = $this->objectName('CUST');
        $this->driver->executeQuery("UPDATE {$cust} SET note = '' WHERE id = 2");

        $this->assertNull($this->driver->executeQuery("SELECT note FROM {$cust} WHERE id = 2")->rows[0][0]);
        $this->driver->rollBackTransaction();
    }

    public function test_row_changes_round_trip_a_19_digit_key(): void
    {
        $table = $this->table('CUST');
        $apply = function (RowChange $change) use ($table): ?int {
            $statement = $this->driver->rowChangeStatement($table, $change);

            return $statement->affectedRows($this->driver->executeQuery($statement->sql, $statement->bindings));
        };

        $this->driver->beginTransaction();
        $this->assertSame(1, $apply(RowChange::update(['ID' => '9223372036854775806'], ['NOTE' => 'it\'s "x"; --', 'BORN' => '2024-02-03 10:00:00'])));
        $this->assertSame(1, $apply(RowChange::insert(['ID' => '9999999999999999999', 'NAME' => "O'Neil", 'EMAIL' => 'oneil@example.test'])));
        $this->assertSame(1, $apply(RowChange::delete(['ID' => 2])));
        $this->driver->commitTransaction();

        $rows = $this->driver->executeQuery('SELECT id, note, born FROM '.$this->objectName('CUST').' ORDER BY id')->rows;
        $this->assertSame(['1', '9223372036854775806', '9999999999999999999'], array_map(static fn (array $row): string => is_scalar($row[0]) ? (string) $row[0] : '', $rows));
        $this->assertSame(['it\'s "x"; --', '2024-02-03 10:00:00'], [$rows[1][1], $rows[1][2]]);
        $this->assertSame(1, $this->driver->countRowsWithKey($table, ['ID' => '9223372036854775806'], new QueryOptions));
    }

    public function test_the_name_guard_refuses_any_other_name(): void
    {
        // The guard refuses every name but this run's fixture names.
        $this->expectException(LogicException::class);

        $this->objectName('lower');
    }
}
