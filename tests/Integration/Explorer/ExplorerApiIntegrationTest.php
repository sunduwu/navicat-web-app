<?php

declare(strict_types=1);

namespace Tests\Integration\Explorer;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The explorer API end to end against REAL servers: MariaDB (DB_IT_MARIADB_*),
 * PostgreSQL (DB_IT_PGSQL_*, needs pdo_pgsql) and a SQLite file in the allowed
 * directory. Each test creates and drops only its own dbstudio_it_* database or file.
 */
#[Group('integration')]
class ExplorerApiIntegrationTest extends TestCase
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
        // Close the app's own connections before dropping the scratch databases. Routes
        // cache their controller instance, which holds the metadata services and through
        // them the open connection, so drop those references too.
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
     * @param  array<string, mixed>  $query
     * @return TestResponse<JsonResponse>
     */
    private function explore(int $id, string $endpoint, array $query = []): TestResponse
    {
        // Each call is a fresh request scope: the connection is reopened lazily.
        $this->app->forgetScopedInstances();

        return $this->getJson(sprintf('/api/connections/%d/explorer/%s?%s', $id, $endpoint, http_build_query($query)));
    }

    /**
     * @param  TestResponse<JsonResponse>  $response
     * @return list<string>
     */
    private static function names(TestResponse $response, string $path = 'data'): array
    {
        $data = $response->json($path);

        return is_array($data) ? array_values(array_map(static fn (array $item): string => (string) $item['name'], $data)) : [];
    }

    /**
     * The entry named $name in the list at $path.
     *
     * @param  TestResponse<JsonResponse>  $response
     * @return array<string, mixed>
     */
    private function item(TestResponse $response, string $name, string $path = 'data'): array
    {
        foreach ((array) $response->json($path) as $entry) {
            if (is_array($entry) && ($entry['name'] ?? null) === $name) {
                return $entry;
            }
        }

        $this->fail(sprintf('No entry named "%s" at %s.', $name, $path));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createAndConnect(array $payload): int
    {
        $id = (int) $this->postJson('/api/connections', $payload)->assertCreated()->json('data.id');
        $this->postJson("/api/connections/{$id}/connect")->assertOk()->assertJsonPath('data.state.status', 'connected');

        return $id;
    }

    public function test_mariadb_tree_and_structure(): void
    {
        if (! extension_loaded('pdo_mysql') || $this->env('DB_IT_MARIADB_HOST') === '' || $this->env('DB_IT_MARIADB_USERNAME') === '') {
            $this->markTestSkipped('DB_IT_MARIADB_* is not configured in .env.testing.');
        }

        $db = 'dbstudio_it_explorer_'.bin2hex(random_bytes(3));
        $admin = new PDO(
            sprintf('mysql:host=%s;port=%d', $this->env('DB_IT_MARIADB_HOST'), (int) $this->env('DB_IT_MARIADB_PORT')),
            $this->env('DB_IT_MARIADB_USERNAME'),
            $this->env('DB_IT_MARIADB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $admin->exec("CREATE DATABASE `{$db}`");
        $this->cleanup[] = static fn () => $admin->exec("DROP DATABASE IF EXISTS `{$db}`");
        $admin->exec("CREATE TABLE `{$db}`.customers (id INT AUTO_INCREMENT PRIMARY KEY, email VARCHAR(190) NOT NULL, UNIQUE KEY uq_email (email)) COMMENT 'People'");
        $admin->exec("CREATE TABLE `{$db}`.`odd/name.x` (id INT PRIMARY KEY, customer_id INT NULL, KEY ix_customer (customer_id), CONSTRAINT fk_odd_customer FOREIGN KEY (customer_id) REFERENCES `{$db}`.customers (id) ON DELETE CASCADE)");
        $admin->exec("CREATE VIEW `{$db}`.v_emails AS SELECT email FROM `{$db}`.customers");
        $admin->exec("CREATE PROCEDURE `{$db}`.add_customer(IN p_email VARCHAR(190), OUT p_id INT)
            BEGIN INSERT INTO `{$db}`.customers (email) VALUES (p_email); SET p_id = LAST_INSERT_ID(); END");
        $admin->exec("CREATE FUNCTION `{$db}`.email_domain(p_email VARCHAR(190)) RETURNS VARCHAR(190) DETERMINISTIC
            RETURN SUBSTRING_INDEX(p_email, '@', -1)");
        $admin->exec("CREATE TRIGGER `{$db}`.customers_lower BEFORE INSERT ON `{$db}`.customers FOR EACH ROW SET NEW.email = LOWER(NEW.email)");

        $id = $this->createAndConnect([
            'name' => 'IT MariaDB', 'type' => 'mariadb',
            'host' => $this->env('DB_IT_MARIADB_HOST'), 'port' => (int) $this->env('DB_IT_MARIADB_PORT'),
            'username' => $this->env('DB_IT_MARIADB_USERNAME'), 'password' => $this->env('DB_IT_MARIADB_PASSWORD'),
            'ssl_mode' => 'prefer', 'connect_timeout' => 5,
        ]);

        $databases = $this->explore($id, 'databases')->assertOk();
        $this->assertContains($db, self::names($databases));
        $this->assertTrue($this->item($databases, 'information_schema', 'data')['isSystem']);

        $this->explore($id, 'schemas', ['database' => $db])->assertOk()->assertExactJson(['data' => []]);

        $objects = $this->explore($id, 'objects', ['database' => $db])->assertOk();
        $this->assertSame(['customers', 'odd/name.x', 'v_emails'], self::names($objects));
        $this->assertSame(['table', 'table', 'view'], array_column($objects->json('data'), 'kind'));
        $this->assertSame('People', $objects->json('data.0.comment'));

        // A table name with "/" and "." travels safely as a query parameter.
        $structure = $this->explore($id, 'structure', ['database' => $db, 'table' => 'odd/name.x'])->assertOk();
        $this->assertSame(['id', 'customer_id'], array_column($structure->json('data.columns'), 'name'));
        $this->assertTrue($structure->json('data.columns.0.primaryKey'));
        $this->assertTrue($structure->json('data.columns.1.nullable'));
        $this->assertContains('ix_customer', array_column($structure->json('data.indexes'), 'name'));
        $this->assertSame('fk_odd_customer', $structure->json('data.foreignKeys.0.name'));
        $this->assertSame('customers', $structure->json('data.foreignKeys.0.referencedTable.name'));
        $this->assertSame('CASCADE', $structure->json('data.foreignKeys.0.onDelete'));

        $customers = $this->explore($id, 'structure', ['database' => $db, 'table' => 'customers'])->assertOk();
        $this->assertTrue($customers->json('data.columns.0.autoIncrement'));
        $this->assertTrue($this->item($customers, 'uq_email', 'data.indexes')['unique']);

        // Views have columns but no indexes or keys.
        $view = $this->explore($id, 'structure', ['database' => $db, 'table' => 'v_emails'])->assertOk();
        $this->assertSame(['email'], array_column($view->json('data.columns'), 'name'));
        $this->assertSame([], $view->json('data.indexes'));

        $this->explore($id, 'structure', ['database' => $db, 'table' => 'no_such_table'])
            ->assertNotFound()
            ->assertJsonPath('error.code', 'object_not_found');

        $this->getJson('/api/connections')->assertJsonPath('data.0.objectTypes', ['table', 'view', 'procedure', 'function', 'trigger']);

        // Procedures and functions, with their arguments.
        $routines = $this->explore($id, 'routines', ['database' => $db])->assertOk();
        $this->assertSame(['add_customer', 'email_domain'], self::names($routines));
        $this->assertSame(['procedure', 'function'], array_column($routines->json('data'), 'kind'));
        $this->assertStringContainsString('IN p_email varchar(190)', (string) $routines->json('data.0.arguments'));
        $this->assertStringContainsString('OUT p_id int', (string) $routines->json('data.0.arguments'));
        $this->assertNull($routines->json('data.0.returnType'));
        $this->assertStringContainsString('varchar(190)', (string) $routines->json('data.1.returnType'));

        $procedure = $this->explore($id, 'definition', ['database' => $db, 'type' => 'procedure', 'name' => 'add_customer'])->assertOk();
        $this->assertStringContainsString('PROCEDURE `add_customer`', (string) $procedure->json('data.definition'));
        $this->assertStringContainsString('LAST_INSERT_ID()', (string) $procedure->json('data.definition'));
        // A procedure is not a function of the same name.
        $this->explore($id, 'definition', ['database' => $db, 'type' => 'function', 'name' => 'add_customer'])->assertNotFound();

        $triggers = $this->explore($id, 'triggers', ['database' => $db])->assertOk();
        $this->assertSame(['customers_lower'], self::names($triggers));
        $this->assertSame(['customers', 'BEFORE', ['INSERT']], [$triggers->json('data.0.table'), $triggers->json('data.0.timing'), $triggers->json('data.0.events')]);

        $trigger = $this->explore($id, 'definition', ['database' => $db, 'type' => 'trigger', 'table' => 'customers', 'name' => 'customers_lower'])->assertOk();
        $this->assertStringContainsString('BEFORE INSERT ON `customers` FOR EACH ROW', (string) $trigger->json('data.definition'));
        $this->assertStringContainsString('LOWER(NEW.email)', (string) $trigger->json('data.definition'));
        $this->explore($id, 'definition', ['database' => $db, 'type' => 'trigger', 'table' => 'v_emails', 'name' => 'customers_lower'])->assertNotFound();

        // Search: every object kind, case-insensitively, without expanding the tree.
        $search = $this->explore($id, 'search', ['database' => $db, 'q' => 'CUSTOMER'])->assertOk();
        $found = array_map(static fn (array $hit): string => $hit['type'].':'.$hit['name'], (array) $search->json('data.results'));
        $this->assertSame(['table:customers', 'procedure:add_customer', 'trigger:customers_lower'], $found);
        $this->assertFalse($search->json('data.truncated'));
        $this->assertSame(['odd/name.x'], self::names($this->explore($id, 'search', ['database' => $db, 'q' => 'name.'])->assertOk(), 'data.results'));

        // Cache: a new table is invisible until refresh=1 or a reconnect.
        $admin->exec("CREATE TABLE `{$db}`.added_later (id INT PRIMARY KEY)");
        $this->assertNotContains('added_later', self::names($this->explore($id, 'objects', ['database' => $db])));
        $this->assertContains('added_later', self::names($this->explore($id, 'objects', ['database' => $db, 'refresh' => 1])));

        $admin->exec("CREATE TABLE `{$db}`.added_later_2 (id INT PRIMARY KEY)");
        $this->postJson("/api/connections/{$id}/reconnect")->assertOk();
        $this->assertContains('added_later_2', self::names($this->explore($id, 'objects', ['database' => $db])));

        // Disconnected: 409, even though the answer is cached.
        $this->postJson("/api/connections/{$id}/disconnect")->assertOk();
        $this->explore($id, 'objects', ['database' => $db])->assertStatus(409)->assertJsonPath('error.code', 'not_connected');
    }

    public function test_postgresql_schemas_and_connection_per_database(): void
    {
        if (! extension_loaded('pdo_pgsql') || $this->env('DB_IT_PGSQL_HOST') === '' || $this->env('DB_IT_PGSQL_USERNAME') === '') {
            $this->markTestSkipped('DB_IT_PGSQL_* is not configured or pdo_pgsql is not loaded.');
        }

        $dsn = static fn (string $database, string $host, string $port): string => sprintf('pgsql:host=%s;port=%d;dbname=%s;connect_timeout=5', $host, (int) $port, $database);
        $host = $this->env('DB_IT_PGSQL_HOST');
        $port = $this->env('DB_IT_PGSQL_PORT') !== '' ? $this->env('DB_IT_PGSQL_PORT') : '5432';
        $username = $this->env('DB_IT_PGSQL_USERNAME');
        $password = $this->env('DB_IT_PGSQL_PASSWORD');
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];

        $db = 'dbstudio_it_explorer_'.bin2hex(random_bytes(3));
        $admin = new PDO($dsn('postgres', $host, $port), $username, $password, $options);
        $admin->exec("CREATE DATABASE \"{$db}\"");
        $this->cleanup[] = static function () use ($admin, $db): void {
            $admin->exec("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$db}' AND pid <> pg_backend_pid()");
            $admin->exec("DROP DATABASE IF EXISTS \"{$db}\"");
        };

        $scratch = new PDO($dsn($db, $host, $port), $username, $password, $options);
        $scratch->exec('CREATE SCHEMA sales');
        $scratch->exec('CREATE TABLE public.customers (id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, email text NOT NULL)');
        $scratch->exec('CREATE TABLE sales.orders (id serial PRIMARY KEY, customer_id integer REFERENCES public.customers (id) ON DELETE SET NULL, total numeric(10,2) NOT NULL DEFAULT 0)');
        $scratch->exec('CREATE INDEX orders_total_idx ON sales.orders (total) WHERE total > 0');
        $scratch->exec('CREATE VIEW sales.big_orders AS SELECT * FROM sales.orders WHERE total > 100');
        $scratch->exec('CREATE MATERIALIZED VIEW sales.totals AS SELECT customer_id, sum(total) AS amount FROM sales.orders GROUP BY customer_id');
        $scratch->exec('CREATE FUNCTION sales.order_total(p_id integer) RETURNS numeric LANGUAGE sql STABLE AS $$ SELECT total FROM sales.orders WHERE id = p_id $$');
        $scratch->exec('CREATE FUNCTION sales.order_total(p_id integer, p_tax numeric) RETURNS numeric LANGUAGE sql STABLE AS $$ SELECT total * (1 + p_tax) FROM sales.orders WHERE id = p_id $$');
        $scratch->exec('CREATE PROCEDURE sales.archive_orders() LANGUAGE sql AS $$ DELETE FROM sales.orders WHERE total = 0 $$');
        $scratch->exec('CREATE FUNCTION sales.touch() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN NEW.total := coalesce(NEW.total, 0); RETURN NEW; END $$');
        $scratch->exec('CREATE TRIGGER orders_touch BEFORE INSERT OR UPDATE ON sales.orders FOR EACH ROW EXECUTE FUNCTION sales.touch()');
        $scratch->exec('ALTER TABLE sales.orders DISABLE TRIGGER orders_touch');
        $scratch = null;

        // The profile's default database is "postgres"; the explorer browses another one.
        $id = $this->createAndConnect([
            'name' => 'IT PostgreSQL', 'type' => 'pgsql', 'host' => $host, 'port' => (int) $port,
            'username' => $username, 'password' => $password, 'database' => 'postgres',
            'ssl_mode' => 'prefer', 'connect_timeout' => 5,
        ]);
        $this->getJson('/api/connections')->assertJsonPath('data.0.supportsSchemas', true);

        $this->assertContains($db, self::names($this->explore($id, 'databases')->assertOk()));

        $schemas = $this->explore($id, 'schemas', ['database' => $db])->assertOk();
        $this->assertContains('public', self::names($schemas));
        $this->assertContains('sales', self::names($schemas));
        $this->assertTrue($this->item($schemas, 'pg_catalog', 'data')['isSystem']);

        $objects = $this->explore($id, 'objects', ['database' => $db, 'schema' => 'sales'])->assertOk();
        $this->assertSame(['big_orders', 'orders', 'totals'], self::names($objects));
        $this->assertSame(['view', 'table', 'materialized_view'], array_column($objects->json('data'), 'kind'));

        $structure = $this->explore($id, 'structure', ['database' => $db, 'schema' => 'sales', 'table' => 'orders'])->assertOk();
        $this->assertSame(['id', 'customer_id', 'total'], array_column($structure->json('data.columns'), 'name'));
        $this->assertTrue($structure->json('data.columns.0.autoIncrement'));
        $this->assertSame('public', $structure->json('data.foreignKeys.0.referencedTable.schema'));
        $this->assertSame('SET NULL', $structure->json('data.foreignKeys.0.onDelete'));
        $partial = $this->item($structure, 'orders_total_idx', 'data.indexes');
        $this->assertNotNull($partial['predicate']);

        // Same table name in the wrong schema: not found.
        $this->explore($id, 'structure', ['database' => $db, 'schema' => 'public', 'table' => 'orders'])->assertNotFound();

        // Overloaded functions are told apart by specificName (the function oid).
        $routines = $this->explore($id, 'routines', ['database' => $db, 'schema' => 'sales'])->assertOk();
        $this->assertSame(['archive_orders', 'order_total', 'order_total', 'touch'], self::names($routines));
        $this->assertSame(['procedure', 'function', 'function', 'function'], array_column($routines->json('data'), 'kind'));
        $this->assertSame(['', 'p_id integer', 'p_id integer, p_tax numeric', ''], array_column($routines->json('data'), 'arguments'));
        $this->assertSame('trigger', $routines->json('data.3.returnType'));
        $this->assertSame('plpgsql', $routines->json('data.3.language'));

        $withTax = $this->explore($id, 'definition', ['database' => $db, 'schema' => 'sales', 'type' => 'function', 'name' => $routines->json('data.2.specificName')])->assertOk();
        $this->assertStringContainsString('FUNCTION sales.order_total(p_id integer, p_tax numeric)', (string) $withTax->json('data.definition'));
        $procedure = $this->explore($id, 'definition', ['database' => $db, 'schema' => 'sales', 'type' => 'procedure', 'name' => $routines->json('data.0.specificName')])->assertOk();
        $this->assertStringContainsString('PROCEDURE sales.archive_orders()', (string) $procedure->json('data.definition'));
        // Wrong kind, wrong schema or a non-oid name: not found.
        $this->explore($id, 'definition', ['database' => $db, 'schema' => 'sales', 'type' => 'function', 'name' => $routines->json('data.0.specificName')])->assertNotFound();
        $this->explore($id, 'definition', ['database' => $db, 'schema' => 'public', 'type' => 'procedure', 'name' => $routines->json('data.0.specificName')])->assertNotFound();
        $this->explore($id, 'definition', ['database' => $db, 'schema' => 'sales', 'type' => 'function', 'name' => 'order_total'])->assertNotFound();
        // Out of the oid range: not found, not a server error.
        $this->explore($id, 'definition', ['database' => $db, 'schema' => 'sales', 'type' => 'function', 'name' => '9999999999'])->assertNotFound();

        $triggers = $this->explore($id, 'triggers', ['database' => $db, 'schema' => 'sales'])->assertOk();
        $this->assertSame(['orders_touch'], self::names($triggers));
        $this->assertSame(['orders', 'BEFORE', ['INSERT', 'UPDATE'], false], [
            $triggers->json('data.0.table'), $triggers->json('data.0.timing'), $triggers->json('data.0.events'), $triggers->json('data.0.enabled'),
        ]);
        $this->assertSame([], $this->explore($id, 'triggers', ['database' => $db, 'schema' => 'public'])->assertOk()->json('data'));

        $trigger = $this->explore($id, 'definition', ['database' => $db, 'schema' => 'sales', 'type' => 'trigger', 'table' => 'orders', 'name' => 'orders_touch'])->assertOk();
        $this->assertStringContainsString('CREATE TRIGGER orders_touch BEFORE INSERT OR UPDATE ON sales.orders', (string) $trigger->json('data.definition'));

        // Search covers every non-system schema of the database.
        $search = $this->explore($id, 'search', ['database' => $db, 'q' => 'order'])->assertOk();
        $found = array_map(static fn (array $hit): string => $hit['type'].':'.$hit['schema'].'.'.$hit['name'], (array) $search->json('data.results'));
        $this->assertSame([
            'view:sales.big_orders', 'table:sales.orders',
            'procedure:sales.archive_orders', 'function:sales.order_total', 'function:sales.order_total',
            'trigger:sales.orders_touch',
        ], $found);
    }

    public function test_sqlite_tree_and_structure(): void
    {
        $file = storage_path('app/sqlite/dbstudio_it_explorer_'.bin2hex(random_bytes(4)).'.sqlite');
        $pdo = new PDO('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE authors (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE books (id INTEGER PRIMARY KEY, author_id INTEGER REFERENCES authors (id) ON DELETE CASCADE, title TEXT)');
        $pdo->exec('CREATE UNIQUE INDEX books_title_uq ON books (title)');
        $pdo->exec('CREATE VIEW titles AS SELECT title FROM books');
        $pdo->exec('CREATE TRIGGER books_title_trim AFTER INSERT ON books BEGIN UPDATE books SET title = trim(title) WHERE id = NEW.id; END');
        $pdo->exec('CREATE TRIGGER "odd ""trigger""" BEFORE DELETE ON authors BEGIN SELECT 1; END');
        $pdo = null;
        $this->cleanup[] = static function () use ($file): void {
            gc_collect_cycles();
            @unlink($file);
        };

        $id = $this->createAndConnect(['name' => 'IT SQLite', 'type' => 'sqlite', 'file_path' => basename($file)]);

        $this->assertSame(['main'], self::names($this->explore($id, 'databases')->assertOk()));
        $this->explore($id, 'schemas', ['database' => 'main'])->assertOk()->assertExactJson(['data' => []]);
        $this->assertSame(['authors', 'books', 'titles'], self::names($this->explore($id, 'objects', ['database' => 'main'])->assertOk()));

        $structure = $this->explore($id, 'structure', ['database' => 'main', 'table' => 'books'])->assertOk();
        $this->assertSame(['id', 'author_id', 'title'], array_column($structure->json('data.columns'), 'name'));
        $this->assertTrue($this->item($structure, 'books_title_uq', 'data.indexes')['unique']);
        $this->assertSame('authors', $structure->json('data.foreignKeys.0.referencedTable.name'));
        $this->assertSame('CASCADE', $structure->json('data.foreignKeys.0.onDelete'));

        // SQLite has triggers but no stored routines.
        $this->getJson('/api/connections')->assertJsonPath('data.0.objectTypes', ['table', 'view', 'trigger']);
        $this->explore($id, 'routines', ['database' => 'main'])->assertOk()->assertExactJson(['data' => []]);
        $this->explore($id, 'definition', ['database' => 'main', 'type' => 'procedure', 'name' => 'x'])->assertNotFound();

        $triggers = $this->explore($id, 'triggers', ['database' => 'main'])->assertOk();
        $this->assertSame(['books_title_trim', 'odd "trigger"'], self::names($triggers));
        $this->assertSame([['books', 'AFTER', ['INSERT']], ['authors', 'BEFORE', ['DELETE']]], array_map(
            static fn (array $trigger): array => [$trigger['table'], $trigger['timing'], $trigger['events']],
            (array) $triggers->json('data'),
        ));

        $definition = $this->explore($id, 'definition', ['database' => 'main', 'type' => 'trigger', 'table' => 'authors', 'name' => 'odd "trigger"'])->assertOk();
        $this->assertStringContainsString('BEFORE DELETE ON authors', (string) $definition->json('data.definition'));

        $this->assertSame(['books', 'books_title_trim'], self::names($this->explore($id, 'search', ['database' => 'main', 'q' => 'book'])->assertOk(), 'data.results'));
    }
}
