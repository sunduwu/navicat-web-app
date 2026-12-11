<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Query\QueryOptions;
use App\Drivers\SQLite\SqliteDriver;
use App\Enums\DriverFeature;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\QueryTimeoutException;
use App\Exceptions\Database\UnsupportedFeatureException;
use PDO;

/**
 * SqliteDriver against real database files in storage/app/sqlite (the allowed
 * directory). Files are named dbstudio_it_* and deleted after each test.
 */
class SqliteDriverTest extends DriverIntegrationTestCase
{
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
}
