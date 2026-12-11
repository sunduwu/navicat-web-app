<?php

declare(strict_types=1);

namespace Tests\Integration\Query;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The SQL editor API end to end against REAL servers: MariaDB (DB_IT_MARIADB_*),
 * PostgreSQL (DB_IT_PGSQL_*, needs pdo_pgsql) and a SQLite file in the allowed
 * directory. Each test creates and drops only its own dbstudio_it_* database or file.
 */
#[Group('integration')]
class QueryApiIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    /** @var list<callable(): mixed> */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->actingAs($this->user);
    }

    protected function tearDown(): void
    {
        // Drop every reference to the app's open connections before dropping the scratch databases.
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        $this->app->forgetScopedInstances();
        gc_collect_cycles();

        foreach (array_reverse($this->cleanup) as $step) {
            $step();
        }

        parent::tearDown();
    }

    private function env(string $key): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        return is_string($value) ? $value : '';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createAndConnect(array $payload): int
    {
        $id = (int) $this->postJson('/api/connections', $payload)->assertCreated()->json('data.id');
        $this->postJson("/api/connections/{$id}/connect")->assertOk();

        return $id;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return TestResponse<JsonResponse>
     */
    private function runSql(int $id, string $sql, array $payload = []): TestResponse
    {
        // Each run is a fresh request scope with its own connection, as in production.
        $this->app->forgetScopedInstances();

        return $this->postJson("/api/connections/{$id}/query", [
            'runId' => sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0xFFFFFFFF), random_int(0, 0xFFFFFFFFFFFF)),
            'sql' => $sql,
        ] + $payload)->assertOk();
    }

    /**
     * @param  TestResponse<JsonResponse>  $response
     * @return list<string>
     */
    private static function statuses(TestResponse $response): array
    {
        return array_column((array) $response->json('data.statements'), 'status');
    }

    public function test_mariadb_scripts(): void
    {
        if (! extension_loaded('pdo_mysql') || $this->env('DB_IT_MARIADB_HOST') === '' || $this->env('DB_IT_MARIADB_USERNAME') === '') {
            $this->markTestSkipped('DB_IT_MARIADB_* is not configured in .env.testing.');
        }

        $db = 'dbstudio_it_query_'.bin2hex(random_bytes(3));
        $admin = new PDO(
            sprintf('mysql:host=%s;port=%d', $this->env('DB_IT_MARIADB_HOST'), (int) $this->env('DB_IT_MARIADB_PORT')),
            $this->env('DB_IT_MARIADB_USERNAME'),
            $this->env('DB_IT_MARIADB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $admin->exec("CREATE DATABASE `{$db}`");
        $this->cleanup[] = static fn () => $admin->exec("DROP DATABASE IF EXISTS `{$db}`");

        $id = $this->createAndConnect([
            'name' => 'IT MariaDB', 'type' => 'mariadb',
            'host' => $this->env('DB_IT_MARIADB_HOST'), 'port' => (int) $this->env('DB_IT_MARIADB_PORT'),
            'username' => $this->env('DB_IT_MARIADB_USERNAME'), 'password' => $this->env('DB_IT_MARIADB_PASSWORD'),
            'ssl_mode' => 'prefer', 'connect_timeout' => 5,
        ]);
        $inDb = ['database' => $db];

        // DDL, DML, a routine with a BEGIN … END body (DELIMITER) and a result set, in one run.
        $script = <<<'SQL'
            CREATE TABLE items (id INT PRIMARY KEY, name VARCHAR(50), price DECIMAL(8,2) NULL);
            INSERT INTO items VALUES (1, 'it''s; fine', 9.50), (2, 'b', NULL);
            DELIMITER $$
            CREATE PROCEDURE add_item(IN p_id INT)
            BEGIN
              INSERT INTO items (id, name) VALUES (p_id, CONCAT('item ', p_id));
              SELECT COUNT(*) AS n FROM items;
            END$$
            DELIMITER ;
            CALL add_item(3);
            SELECT id, name, price FROM items ORDER BY id;
            SQL;
        $run = $this->runSql($id, $script, $inDb);
        $this->assertSame(array_fill(0, 5, 'succeeded'), self::statuses($run));
        $this->assertSame(2, $run->json('data.statements.1.affectedRows'));
        $this->assertSame([[1, "it's; fine", '9.50'], [2, 'b', null], [3, 'item 3', null]], $run->json('data.statements.4.rows'));
        $this->assertSame(['id', 'name', 'price'], array_column((array) $run->json('data.statements.4.columns'), 'name'));
        $this->assertSame(['startLine' => 4, 'startColumn' => 1], array_slice((array) $run->json('data.statements.2.range'), 0, 2));

        // ROLLBACK inside the script undoes; a transaction left open is rolled back at the end.
        $this->runSql($id, "START TRANSACTION;\nDELETE FROM items;\nROLLBACK;", $inDb)->assertJsonPath('data.transactionRolledBack', false);
        $this->runSql($id, "BEGIN;\nDELETE FROM items WHERE id = 1;", $inDb)->assertJsonPath('data.transactionRolledBack', true);
        $this->runSql($id, 'BEGIN; UPDATE items SET name = \'c\' WHERE id = 2; COMMIT;', $inDb);
        $this->assertSame([[1], [2], [3]], $this->runSql($id, 'SELECT id FROM items ORDER BY id', $inDb)->json('data.statements.0.rows'));
        $this->assertSame([['c']], $this->runSql($id, 'SELECT name FROM items WHERE id = 2', $inDb)->json('data.statements.0.rows'));

        // An error stops the run; the engine's message comes back with its codes.
        $failed = $this->runSql($id, 'SELECT 1; SELECT nope FROM items; SELECT 3', $inDb);
        $this->assertSame(['succeeded', 'failed'], self::statuses($failed));
        $this->assertSame('1054', $failed->json('data.statements.1.error.engineCode'));
        $this->assertStringContainsString('nope', (string) $failed->json('data.statements.1.error.message'));
        $this->assertSame(1, $failed->json('data.notRun'));

        // Row limit; the current statement only.
        $limited = $this->runSql($id, 'SELECT id FROM items', $inDb + ['maxRows' => 2]);
        $this->assertSame(2, $limited->json('data.statements.0.rowCount'));
        $this->assertTrue($limited->json('data.statements.0.truncated'));
        $this->runSql($id, "SELECT 1;\nSELECT 2;", $inDb + ['cursor' => ['line' => 2, 'column' => 1]])
            ->assertJsonPath('data.statementCount', 1)
            ->assertJsonPath('data.statements.0.rows', [[2]]);

        $this->getJson('/api/query-history')->assertOk()->assertJsonPath('meta.total', 9);
    }

    public function test_postgresql_scripts(): void
    {
        if (! extension_loaded('pdo_pgsql') || $this->env('DB_IT_PGSQL_HOST') === '' || $this->env('DB_IT_PGSQL_USERNAME') === '') {
            $this->markTestSkipped('DB_IT_PGSQL_* is not configured or pdo_pgsql is not loaded.');
        }

        $host = $this->env('DB_IT_PGSQL_HOST');
        $port = $this->env('DB_IT_PGSQL_PORT') !== '' ? $this->env('DB_IT_PGSQL_PORT') : '5432';
        $username = $this->env('DB_IT_PGSQL_USERNAME');
        $password = $this->env('DB_IT_PGSQL_PASSWORD');
        $db = 'dbstudio_it_query_'.bin2hex(random_bytes(3));
        $admin = new PDO(sprintf('pgsql:host=%s;port=%d;dbname=postgres;connect_timeout=5', $host, (int) $port), $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $admin->exec("CREATE DATABASE \"{$db}\"");
        $this->cleanup[] = static function () use ($admin, $db): void {
            $admin->exec("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$db}' AND pid <> pg_backend_pid()");
            $admin->exec("DROP DATABASE IF EXISTS \"{$db}\"");
        };

        $id = $this->createAndConnect([
            'name' => 'IT PostgreSQL', 'type' => 'pgsql', 'host' => $host, 'port' => (int) $port,
            'username' => $username, 'password' => $password, 'database' => 'postgres',
            'ssl_mode' => 'prefer', 'connect_timeout' => 5,
        ]);
        $inDb = ['database' => $db];

        $script = <<<'SQL'
            CREATE TABLE items (id int PRIMARY KEY, name text);
            CREATE FUNCTION label(p int) RETURNS text LANGUAGE plpgsql AS $$
            BEGIN
              RETURN 'item ' || p || ';';
            END $$;
            INSERT INTO items SELECT g, label(g) FROM generate_series(1, 3) g;
            SELECT id, name FROM items ORDER BY id;
            SQL;
        $run = $this->runSql($id, $script, $inDb);
        $this->assertSame(array_fill(0, 4, 'succeeded'), self::statuses($run));
        $this->assertSame(3, $run->json('data.statements.2.affectedRows'));
        $this->assertSame([[1, 'item 1;'], [2, 'item 2;'], [3, 'item 3;']], $run->json('data.statements.3.rows'));

        // The user's transaction: statements inside it (SELECT included) see its changes,
        // and ROLLBACK really undoes them.
        $tx = $this->runSql($id, "BEGIN;\nDELETE FROM items WHERE id = 1;\nSELECT count(*) FROM items;\nROLLBACK;\nSELECT count(*) FROM items;", $inDb);
        $this->assertSame(array_fill(0, 5, 'succeeded'), self::statuses($tx));
        $this->assertSame([[2]], $tx->json('data.statements.2.rows'));
        $this->assertSame([[3]], $tx->json('data.statements.4.rows'));

        // An error aborts the user's transaction until ROLLBACK, as in psql.
        $aborted = $this->runSql($id, "BEGIN;\nSELECT 1/0;\nSELECT 1;\nROLLBACK;\nSELECT 2;", $inDb + ['stopOnError' => false]);
        $this->assertSame(['succeeded', 'failed', 'failed', 'succeeded', 'succeeded'], self::statuses($aborted));
        $this->assertSame('25P02', $aborted->json('data.statements.2.error.sqlState'));
        $this->assertSame([[2]], $aborted->json('data.statements.4.rows'));

        // Left open: rolled back at the end of the run.
        $this->runSql($id, 'BEGIN; DELETE FROM items;', $inDb)->assertJsonPath('data.transactionRolledBack', true);
        $this->runSql($id, 'BEGIN; UPDATE items SET name = \'kept\' WHERE id = 3; COMMIT;', $inDb)->assertJsonPath('data.transactionRolledBack', false);
        $this->assertSame([[3, 'kept']], $this->runSql($id, 'SELECT id, name FROM items WHERE id >= 3', $inDb)->json('data.statements.0.rows'));
        $this->assertSame([[3]], $this->runSql($id, 'SELECT count(*) FROM items', $inDb)->json('data.statements.0.rows'));

        // Statements that cannot run in a transaction block still work outside one.
        $this->assertSame(['succeeded'], self::statuses($this->runSql($id, 'VACUUM items', $inDb)));
    }

    public function test_sqlite_scripts(): void
    {
        $file = storage_path('app/sqlite/dbstudio_it_query_'.bin2hex(random_bytes(4)).'.sqlite');
        touch($file);
        $this->cleanup[] = static function () use ($file): void {
            gc_collect_cycles();
            @unlink($file);
        };

        $id = $this->createAndConnect(['name' => 'IT SQLite', 'type' => 'sqlite', 'file_path' => basename($file)]);

        $script = <<<'SQL'
            CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT, updated INTEGER DEFAULT 0);
            CREATE TRIGGER items_touch AFTER UPDATE OF name ON items BEGIN
              UPDATE items SET updated = CASE WHEN new.name IS NULL THEN 0 ELSE 1 END WHERE id = new.id;
            END;
            INSERT INTO items (id, name) VALUES (1, 'a'), (2, 'b');
            UPDATE items SET name = 'c' WHERE id = 2;
            SELECT id, name, updated FROM items ORDER BY id;
            SQL;
        $run = $this->runSql($id, $script);
        $this->assertSame(array_fill(0, 5, 'succeeded'), self::statuses($run));
        $this->assertSame([[1, 'a', 0], [2, 'c', 1]], $run->json('data.statements.4.rows'));

        $this->runSql($id, "BEGIN;\nDELETE FROM items;\nROLLBACK;")->assertJsonPath('data.transactionRolledBack', false);
        $this->runSql($id, 'BEGIN; DELETE FROM items;')->assertJsonPath('data.transactionRolledBack', true);
        $this->assertSame([[2]], $this->runSql($id, 'SELECT count(*) FROM items')->json('data.statements.0.rows'));

        // Files outside the connection stay unreachable.
        $attach = $this->runSql($id, "ATTACH DATABASE 'other.sqlite' AS other");
        $this->assertSame(['failed'], self::statuses($attach));
        $this->assertStringContainsString('ATTACH', (string) $attach->json('data.statements.0.error.message'));
    }
}
