<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Export\RawBytes;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Database\Schema\TableDefinition;
use App\Data\Export\SqlExportOptions;
use App\Drivers\SQLite\SqliteDriver;
use App\Enums\DatabaseObjectType;
use App\Enums\DriverFeature;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\QueryTimeoutException;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Exceptions\Database\UnsupportedFeatureException;
use PDO;

/**
 * SqliteDriver against real database files in storage/app/sqlite (the allowed
 * directory). Files are named dbstudio_it_* and deleted after each test.
 */
class SqliteDriverTest extends DriverIntegrationTestCase
{
    use ObjectEditingIntegration;
    use RowExportIntegration;
    use RowImportIntegration;
    use SqlExportIntegration;

    private ?string $path = null;

    protected function makeDriver(): DatabaseDriverInterface
    {
        return new SqliteDriver;
    }

    protected function config(array $overrides = []): ConnectionConfig
    {
        if (! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('PHP extension pdo_sqlite is not loaded.');
        }

        $path = $overrides['filePath'] ?? $this->path();

        return new ConnectionConfig(
            id: is_string($overrides['id'] ?? null) ? $overrides['id'] : 'profile:it',
            type: $this->makeDriver()->type(),
            filePath: is_string($path) ? $path : null,
            queryTimeoutSeconds: 10,
        );
    }

    protected function fixtureDatabase(): string
    {
        return 'main';
    }

    protected function integerType(): string
    {
        return 'INTEGER';
    }

    protected function widenedEmailType(string $current): string
    {
        return 'VARCHAR(191)';
    }

    protected function slowStatement(): string
    {
        return '';
    }

    private function path(): string
    {
        return $this->path ??= storage_path('app/sqlite/dbstudio_it_'.bin2hex(random_bytes(4)).'.sqlite');
    }

    protected function createFixture(): void
    {
        $pdo = new PDO('sqlite:'.$this->path(), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE dbs_customers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            email TEXT NOT NULL UNIQUE,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            note TEXT NULL
        )');
        $pdo->exec('CREATE TABLE dbs_orders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES dbs_customers (id) ON DELETE CASCADE,
            total NUMERIC NOT NULL,
            payload BLOB NULL
        )');
        $pdo->exec('CREATE INDEX dbs_orders_total_idx ON dbs_orders (total)');
        $pdo->exec('CREATE VIEW dbs_big_customers AS SELECT id, name FROM dbs_customers WHERE id > 1');
        $pdo->exec("INSERT INTO dbs_customers (name, email) VALUES ('Ada', 'ada@example.test'), ('Grace', 'grace@example.test'), ('Edsger', 'edsger@example.test')");
        $pdo->exec("INSERT INTO dbs_orders (customer_id, total, payload) VALUES (1, 10.50, X'DEADBEEF')");
    }

    protected function dropFixture(): void
    {
        if ($this->path !== null && is_file($this->path) && str_starts_with(basename($this->path), 'dbstudio_it_')) {
            gc_collect_cycles(); // release PDO handles before unlinking on Windows
            @unlink($this->path);
            @unlink($this->path.'.copy');
        }
    }

    /**
     * SQLite has no statement timeout reachable from PDO. The query timeout becomes the
     * busy timeout: a statement waiting on another connection's lock gives up after it.
     */
    public function test_query_cancellation_is_unsupported(): void
    {
        $this->assertNull($this->driver->sessionId());
        $this->expectException(UnsupportedFeatureException::class);

        $this->driver->cancelSession('1');
    }

    public function test_statement_timeout_is_enforced(): void
    {
        $this->assertFalse($this->driver->capabilities()->supports(DriverFeature::QueryCancellation));

        $locker = new PDO('sqlite:'.$this->path(), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $locker->exec('BEGIN EXCLUSIVE');

        $started = microtime(true);

        try {
            $this->driver->executeQuery("UPDATE dbs_customers SET note = 'blocked'", [], new QueryOptions(timeoutSeconds: 1));
            $this->fail('Expected the locked write to time out.');
        } catch (QueryTimeoutException $exception) {
            $this->assertSame('query_timeout', $exception->errorCode());
        } finally {
            $locker->exec('ROLLBACK');
            $locker = null;
        }

        $elapsed = microtime(true) - $started;
        $this->assertGreaterThan(0.8, $elapsed);
        $this->assertLessThan(4, $elapsed);
        $this->assertSame(1, $this->driver->executeQuery("UPDATE dbs_customers SET note = 'ok' WHERE id = 1")->affectedRows);
    }

    public function test_missing_file_is_not_created(): void
    {
        $missing = storage_path('app/sqlite/dbstudio_it_missing_'.bin2hex(random_bytes(4)).'.sqlite');

        try {
            $this->makeDriver()->connect($this->config(['filePath' => $missing]));
            $this->fail('Expected the connection to fail.');
        } catch (ConnectionFailedException) {
            $this->assertFileDoesNotExist($missing);
        }
    }

    public function test_a_file_that_is_not_a_database_is_rejected(): void
    {
        $bogus = storage_path('app/sqlite/dbstudio_it_bogus_'.bin2hex(random_bytes(4)).'.sqlite');
        file_put_contents($bogus, str_repeat('not a database ', 200));

        try {
            $this->expectException(ConnectionFailedException::class);
            $this->makeDriver()->connect($this->config(['filePath' => $bogus]));
        } finally {
            gc_collect_cycles();
            @unlink($bogus);
        }
    }

    public function test_foreign_keys_are_enforced_on_the_connection(): void
    {
        $this->driver->executeQuery('DELETE FROM dbs_customers WHERE id = 1');

        $this->assertSame(0, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM dbs_orders')), 'ON DELETE CASCADE ran.');
    }

    public function test_attach_cannot_open_files_outside_the_allowed_directory(): void
    {
        $outside = storage_path('framework/dbstudio_it_attach_'.bin2hex(random_bytes(4)).'.php');

        try {
            $this->driver->executeQuery("ATTACH DATABASE '".$outside."' AS shell");
            $this->fail('ATTACH must be refused.');
        } catch (QueryExecutionException $exception) {
            $this->assertStringContainsString('ATTACH', $exception->getMessage());
        } finally {
            $created = is_file($outside);
            @unlink($outside);
        }

        $this->assertFalse($created, 'No file may be created by a refused ATTACH.');
        $this->assertSame(['main'], array_map(static fn ($db): string => $db->name, $this->driver->getDatabases()));
    }

    public function test_vacuum_into_is_refused_but_plain_vacuum_works(): void
    {
        $target = storage_path('framework/dbstudio_it_copy_'.bin2hex(random_bytes(4)).'.sqlite');

        try {
            $this->driver->executeQuery("VACUUM INTO '".$target."'");
            $this->fail('VACUUM INTO must be refused.');
        } catch (QueryExecutionException) {
            $this->assertFileDoesNotExist($target);
        } finally {
            @unlink($target);
        }

        $this->assertFalse($this->driver->executeQuery('VACUUM')->hasResultSet());
    }

    public function test_statement_batches_are_rejected_instead_of_silently_truncated(): void
    {
        try {
            $this->driver->executeQuery('SELECT 1; DELETE FROM dbs_orders');
            $this->fail('A batch must be refused.');
        } catch (QueryExecutionException $exception) {
            $this->assertStringContainsString('one SQL statement', $exception->getMessage());
        }

        $this->assertSame(1, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM dbs_orders;  -- trailing comment')));
    }

    public function test_rebuild_keeps_indexes_triggers_and_rows(): void
    {
        $this->driver->executeQuery('CREATE TABLE dbs_audit (msg TEXT)');
        $this->driver->executeQuery("CREATE TRIGGER dbs_orders_audit AFTER INSERT ON dbs_orders BEGIN INSERT INTO dbs_audit (msg) VALUES ('order'); END");

        $plan = $this->changeTable('dbs_orders', function (array $d): array {
            $d['columns'][2]['type'] = 'REAL';
            $d['columns'][] = ['name' => 'stamp', 'type' => 'TEXT', 'nullable' => false, 'default' => ['kind' => 'expression', 'value' => 'CURRENT_TIMESTAMP']];

            return $d;
        });

        $this->assertTrue($plan->rebuild);
        $after = $this->definition('dbs_orders');
        $this->assertSame('REAL', $after->column('total')?->type);
        $this->assertSame(['dbs_orders_total_idx'], array_map(static fn ($i) => $i->name, $after->indexes));
        $this->assertCount(1, $after->foreignKeys);
        $this->assertTrue($after->column('id')?->autoIncrement);
        $this->assertSame([[1, 1, 10.5]], $this->driver->executeQuery('SELECT id, customer_id, total FROM dbs_orders')->rows);

        $this->driver->executeQuery('INSERT INTO dbs_orders (customer_id, total) VALUES (2, 3)');
        $this->assertSame(1, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM dbs_audit')), 'The trigger was recreated.');
        $this->assertSame([], $this->driver->executeQuery('PRAGMA foreign_key_check')->rows);
        $this->assertSame(1, $this->firstInt($this->driver->executeQuery('PRAGMA foreign_keys')), 'Foreign keys are enforced again.');
    }

    public function test_rebuild_refused_with_check_constraint(): void
    {
        $this->driver->executeQuery('CREATE TABLE dbs_checked (id INTEGER PRIMARY KEY, qty INTEGER CHECK (qty > 0))');
        $current = $this->definition('dbs_checked');
        $data = $current->toArray();
        $data['columns'][1]['type'] = 'REAL';

        $this->expectException(SchemaChangeRejectedException::class);
        $this->schemaEditor()->planTableChange($current, TableDefinition::fromArray($data, $current->table));
    }

    public function test_rebuild_that_breaks_a_reference_is_rolled_back(): void
    {
        $this->driver->executeQuery('PRAGMA foreign_keys = OFF');
        $this->driver->executeQuery('INSERT INTO dbs_orders (customer_id, total) VALUES (99, 1)');
        $this->driver->executeQuery('PRAGMA foreign_keys = ON');
        $current = $this->definition('dbs_orders');
        $data = $current->toArray();
        $data['columns'][2]['type'] = 'REAL';

        $result = $this->schemaEditor()->applySchemaPlan($this->schemaEditor()->planTableChange($current, TableDefinition::fromArray($data, $current->table)), new QueryOptions);

        $this->assertFalse($result->succeeded);
        $this->assertSame('schema_check_failed', $result->errorCode);
        $this->assertSame('NUMERIC', $this->definition('dbs_orders')->column('total')?->type);
        $this->assertSame(1, $this->firstInt($this->driver->executeQuery('PRAGMA foreign_keys')));
    }

    public function test_rebuild_that_would_break_incoming_foreign_keys_is_refused(): void
    {
        $current = $this->definition('dbs_customers');
        $data = $current->toArray();
        $data['name'] = 'dbs_clients';
        $data['columns'][1]['type'] = 'VARCHAR(200)'; // forces a rebuild

        try {
            $this->schemaEditor()->planTableChange($current, TableDefinition::fromArray($data, $current->table));
            $this->fail('Expected the rebuild to be refused.');
        } catch (SchemaChangeRejectedException $exception) {
            $this->assertSame('rebuild_refused', $exception->errorCode());
            $this->assertStringContainsString('dbs_orders', $exception->getMessage());
        }
    }

    protected function objectFixtures(): array
    {
        $this->driver->executeQuery("CREATE TRIGGER dbs_trg AFTER INSERT ON dbs_customers BEGIN UPDATE dbs_customers SET note = 'from trigger' WHERE id = NEW.id; END");

        return [
            $this->objectRef(DatabaseObjectType::View, 'dbs_big_customers'),
            $this->objectRef(DatabaseObjectType::Trigger, 'dbs_trg', 'dbs_customers'),
        ];
    }

    public function test_saving_a_view_keeps_its_triggers(): void
    {
        $this->driver->executeQuery("CREATE TRIGGER dbs_vtrg INSTEAD OF INSERT ON dbs_big_customers BEGIN UPDATE dbs_customers SET note = 'via view'; END");
        $trigger = $this->objectRef(DatabaseObjectType::Trigger, 'dbs_vtrg', 'dbs_big_customers');
        $view = $this->objectRef(DatabaseObjectType::View, 'dbs_big_customers');
        $before = $this->objectEditor()->readObjectDefinition($trigger);
        $this->assertNotNull($before);

        $result = $this->saveObject($view, 'CREATE VIEW dbs_big_customers AS SELECT id, name FROM dbs_customers');

        $this->assertTrue($result->succeeded, (string) $result->message);
        $this->assertSame($before, $this->objectEditor()->readObjectDefinition($trigger));
    }

    public function test_export_tells_blobs_from_text_by_value(): void
    {
        $this->driver->executeQuery('CREATE TABLE dbs_any (a, b BLOB)');
        $this->driver->executeQuery("INSERT INTO dbs_any VALUES (X'616263', 'text'), ('abc', 1.5)");
        $exporter = $this->exporter();
        $exporter->beginExport(30);

        $this->assertEquals([[new RawBytes('abc'), 'text'], ['abc', 1.5]], $this->rowsOf($exporter->streamTable($this->table('dbs_any'), new TableDataRequest)));
        $exporter->endExport();
    }

    public function test_query_export_cannot_reach_other_files(): void
    {
        $this->assertExportRefused("ATTACH DATABASE ':memory:' AS other");
    }

    public function test_sql_export_of_a_full_text_table_can_be_restored(): void
    {
        $this->driver->executeQuery('CREATE VIRTUAL TABLE dbs_docs USING fts5(title, body)');
        $this->driver->executeQuery("INSERT INTO dbs_docs (title, body) VALUES ('One', 'the quick fox'), ('Two', 'a lazy dog')");

        [$sql, $omitted] = $this->sqlExport(['dbs_docs', 'dbs_docs_config', 'dbs_docs_data', 'dbs_customers'], new SqlExportOptions(dropTables: true));

        $this->assertSame([
            '"dbs_docs_config" belongs to a virtual table, which creates and fills it: it is not in the file.',
            '"dbs_docs_data" belongs to a virtual table, which creates and fills it: it is not in the file.',
        ], $omitted);
        $target = $this->emptyDatabase();
        $this->runScript($target, $sql);
        $this->runScript($target, $sql);
        $this->assertSame('One', $target->executeQuery("SELECT title FROM dbs_docs WHERE dbs_docs MATCH 'quick'")->rows[0][0] ?? null);
        $target->disconnect();
    }

    protected function restoreDatabaseName(): string
    {
        return 'main';
    }

    protected function emptyDatabase(): DatabaseDriverInterface
    {
        $path = $this->path().'.copy';
        @unlink($path);
        touch($path);
        $driver = $this->makeDriver();
        $driver->connect($this->config(['filePath' => $path]));

        return $driver;
    }

    protected function createTypesTable(): void
    {
        $this->driver->executeQuery("CREATE TABLE dbs_types (
            id INTEGER PRIMARY KEY AUTOINCREMENT, label TEXT DEFAULT 'it''s', big NUMERIC, price NUMERIC, ratio REAL,
            body TEXT, raw BLOB, anything, \"Odd \"\"name\"\"\" TEXT,
            doubled NUMERIC GENERATED ALWAYS AS (price * 2) STORED,
            CHECK (price > -2), UNIQUE (label, big) -- the end
        )");
        $this->driver->executeQuery('CREATE INDEX dbs_types_lower ON dbs_types (lower(label) DESC) WHERE price > 0');
        $this->driver->executeQuery(
            "INSERT INTO dbs_types (id, label, big, price, ratio, body, raw, anything) VALUES
             (-9223372036854775808, '', 9223372036854775807, 0.1, 9e999, ?, X'00FF27', X'616263'),
             (1, NULL, '9007199254740993', -1, 1.0, '', 'text in a blob column', CAST(X'610062' AS TEXT)),
             (2, 'x', -9e999, 2, 5e-324, NULL, NULL, 1.0),
             (7, 'gone', 1, 1, 1, '', '', 1)",
            ["quote ' double \" back\\slash \\n \r\n\ttab ; -- /* 😀 日本"],
        );
        $this->driver->executeQuery('DELETE FROM dbs_types WHERE id = 7');
    }

    protected function createTrigger(): void
    {
        $this->driver->executeQuery("CREATE TRIGGER dbs_touch AFTER UPDATE OF name ON dbs_customers BEGIN UPDATE dbs_customers SET note = 'touched' WHERE id = NEW.id; END");
    }
}
