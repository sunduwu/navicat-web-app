<?php

declare(strict_types=1);

namespace Tests\Integration\Schema;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The table designer API end to end against REAL servers: MariaDB (DB_IT_MARIADB_*),
 * PostgreSQL (DB_IT_PGSQL_*, needs pdo_pgsql) and a SQLite file in the allowed
 * directory. Each test creates and drops only its own dbstudio_it_* database or file.
 *
 * Scenario per engine: create → add rows → alter (rename + add column) → stale save
 * refused → rename table → drop refused while referenced → drop.
 */
#[Group('integration')]
class SchemaApiIntegrationTest extends TestCase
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
    private function send(string $method, string $path, int $id, array $payload): TestResponse
    {
        // Each request is a fresh scope with its own connection, as in production.
        $this->app->forgetScopedInstances();

        return $method === 'GET'
            ? $this->getJson("/api/connections/{$id}/{$path}?".http_build_query($payload))
            : $this->postJson("/api/connections/{$id}/{$path}", $payload);
    }

    /**
     * Preview, then apply exactly the previewed plan.
     *
     * @param  array<string, mixed>  $payload
     * @return TestResponse<JsonResponse>
     */
    private function save(int $id, array $payload): TestResponse
    {
        $hash = $this->send('POST', 'schema/table/preview', $id, $payload)->assertOk()->json('data.planHash');

        return $this->send('POST', 'schema/table/apply', $id, $payload + ['planHash' => $hash]);
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private static function column(array $definition, string $name): int
    {
        $index = array_search($name, array_column($definition['columns'], 'name'), true);
        self::assertIsInt($index, "No column {$name}.");

        return $index;
    }

    /**
     * The same scenario on every engine.
     *
     * @param  array{database: string, schema?: string|null}  $location
     */
    private function exercise(int $id, array $location, string $int, string $text): void
    {
        $none = ['kind' => 'none', 'value' => null];
        $created = $this->save($id, $location + ['table' => null, 'definition' => [
            'name' => 'widgets',
            'columns' => [
                ['name' => 'id', 'type' => $int, 'nullable' => false, 'autoIncrement' => true, 'default' => $none],
                ['name' => 'label', 'type' => $text, 'nullable' => false, 'default' => ['kind' => 'literal', 'value' => "it's"]],
            ],
            'primaryKey' => ['id'],
            'indexes' => [['name' => 'widgets_label_idx', 'columns' => ['label'], 'kind' => 'index']],
        ]])->assertOk()->assertJsonPath('data.definition.name', 'widgets');
        $this->assertNotEmpty($created->json('data.applied'));

        $widgets = $location + ['table' => 'widgets'];
        $this->send('POST', 'data/changes', $id, $widgets + ['changes' => [
            ['type' => 'insert', 'values' => ['label' => 'first']],
            ['type' => 'insert', 'values' => []],
        ]])->assertOk();

        // Alter: rename a column (the index follows), add one.
        $read = $this->send('GET', 'schema/table', $id, $widgets)->assertOk();
        $version = $read->json('data.version');
        $definition = $read->json('data.definition');
        $this->assertSame($created->json('data.version'), $version);
        $definition['columns'][self::column($definition, 'label')]['name'] = 'title';
        $definition['indexes'][0]['columns'] = ['title'];
        $definition['columns'][] = ['name' => 'qty', 'originalName' => null, 'type' => $int, 'nullable' => true, 'default' => $none];
        $altered = $this->save($id, $widgets + ['definition' => $definition, 'baseVersion' => $version])->assertOk();
        $this->assertSame(['id', 'title', 'qty'], array_column((array) $altered->json('data.definition.columns'), 'name'));
        $this->assertSame([[1, 'first', null], [2, "it's", null]], $this->send('POST', 'data/rows', $id, $widgets)->assertOk()->json('data.rows'));

        // The same save from the old version is refused: the table changed since.
        $this->send('POST', 'schema/table/preview', $id, $widgets + ['definition' => $definition, 'baseVersion' => $version])
            ->assertStatus(409)->assertJsonPath('error.code', 'schema_stale');

        // Rename the table (dry run first).
        $this->send('POST', 'schema/table/action', $id, $widgets + ['action' => 'rename', 'newName' => 'gadgets', 'dryRun' => true])
            ->assertOk()->assertJsonPath('data.empty', false);
        $this->send('GET', 'schema/table', $id, $widgets)->assertOk();
        $this->send('POST', 'schema/table/action', $id, $widgets + ['action' => 'rename', 'newName' => 'gadgets'])
            ->assertOk()->assertJsonPath('data.definition.name', 'gadgets');
        $this->send('GET', 'schema/table', $id, $widgets)->assertNotFound();

        // A referenced table cannot be dropped.
        $gadgets = $location + ['table' => 'gadgets'];
        $this->save($id, $location + ['table' => null, 'definition' => [
            'name' => 'parts',
            'columns' => [
                ['name' => 'id', 'type' => $int, 'nullable' => false, 'default' => $none],
                ['name' => 'gadget_id', 'type' => $int, 'nullable' => false, 'default' => $none],
            ],
            'primaryKey' => ['id'],
            'foreignKeys' => [[
                'name' => 'parts_gadget_fk', 'columns' => ['gadget_id'], 'referencedSchema' => $location['schema'] ?? null,
                'referencedTable' => 'gadgets', 'referencedColumns' => ['id'], 'onDelete' => 'CASCADE',
            ]],
        ]])->assertOk();
        $this->send('GET', 'schema/table', $id, $gadgets)->assertOk()->assertJsonPath('data.referencedBy.0.table', 'parts');
        $this->send('POST', 'schema/table/action', $id, $gadgets + ['action' => 'drop', 'confirmName' => 'gadgets'])
            ->assertUnprocessable()->assertJsonPath('error.code', 'referenced_table');
        $this->send('POST', 'schema/table/action', $id, $gadgets + ['action' => 'truncate'])
            ->assertUnprocessable()->assertJsonPath('error.code', 'referenced_table');

        // Drop: the confirmation must match exactly.
        $parts = $location + ['table' => 'parts'];
        $this->send('POST', 'schema/table/action', $id, $parts + ['action' => 'drop', 'confirmName' => 'PARTS'])->assertUnprocessable();
        $this->send('POST', 'schema/table/action', $id, $parts + ['action' => 'drop', 'confirmName' => 'parts'])->assertOk();
        $this->send('POST', 'schema/table/action', $id, $gadgets + ['action' => 'truncate'])->assertOk();
        $this->assertSame([], $this->send('POST', 'data/rows', $id, $gadgets)->assertOk()->json('data.rows'));
        $this->send('POST', 'schema/table/action', $id, $gadgets + ['action' => 'drop', 'confirmName' => 'gadgets'])->assertOk();
        $this->send('GET', 'schema/table', $id, $gadgets)->assertNotFound();
    }

    public function test_mariadb(): void
    {
        if (! extension_loaded('pdo_mysql') || $this->env('DB_IT_MARIADB_HOST') === '' || $this->env('DB_IT_MARIADB_USERNAME') === '') {
            $this->markTestSkipped('DB_IT_MARIADB_* is not configured in .env.testing.');
        }

        $db = 'dbstudio_it_schema_'.bin2hex(random_bytes(3));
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

        $this->exercise($id, ['database' => $db], 'int', 'varchar(40)');
    }

    public function test_postgresql(): void
    {
        if (! extension_loaded('pdo_pgsql') || $this->env('DB_IT_PGSQL_HOST') === '' || $this->env('DB_IT_PGSQL_USERNAME') === '') {
            $this->markTestSkipped('DB_IT_PGSQL_* is not configured or pdo_pgsql is not loaded.');
        }

        $host = $this->env('DB_IT_PGSQL_HOST');
        $port = $this->env('DB_IT_PGSQL_PORT') !== '' ? $this->env('DB_IT_PGSQL_PORT') : '5432';
        $username = $this->env('DB_IT_PGSQL_USERNAME');
        $password = $this->env('DB_IT_PGSQL_PASSWORD');
        $db = 'dbstudio_it_schema_'.bin2hex(random_bytes(3));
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

        $this->exercise($id, ['database' => $db, 'schema' => 'public'], 'integer', 'varchar(40)');
    }

    public function test_sqlite(): void
    {
        $file = storage_path('app/sqlite/dbstudio_it_schema_'.bin2hex(random_bytes(4)).'.sqlite');
        // An empty database file in the allowed directory.
        $scratch = new PDO('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $scratch->exec('PRAGMA user_version = 1');
        $scratch = null;
        $this->cleanup[] = static function () use ($file): void {
            gc_collect_cycles();
            @unlink($file);
        };

        $id = $this->createAndConnect(['name' => 'IT SQLite', 'type' => 'sqlite', 'file_path' => basename($file)]);

        $this->exercise($id, ['database' => 'main'], 'INTEGER', 'VARCHAR(40)');
    }
}
