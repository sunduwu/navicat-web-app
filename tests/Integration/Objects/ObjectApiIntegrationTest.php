<?php

declare(strict_types=1);

namespace Tests\Integration\Objects;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The object editor API end to end against a SQLite file in the allowed directory
 * (dbstudio_it_objects_*.sqlite, deleted afterwards): create a view, edit it, see a
 * stale save refused, rename refused, analyze the table, drop the view. The engine
 * paths of MariaDB and PostgreSQL are covered by tests/Integration/Drivers.
 */
#[Group('integration')]
class ObjectApiIntegrationTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<callable(): mixed> */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->role(Role::DatabaseAdministrator)->create());
    }

    protected function tearDown(): void
    {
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

    /**
     * @param  array<string, mixed>  $payload
     * @return TestResponse<JsonResponse>
     */
    private function send(string $method, string $path, int $id, array $payload): TestResponse
    {
        $this->app->forgetScopedInstances();
        $payload += ['database' => 'main', 'kind' => 'view'];

        return $method === 'GET'
            ? $this->getJson("/api/connections/{$id}/schema/object{$path}?".http_build_query($payload))
            : $this->postJson("/api/connections/{$id}/schema/object{$path}", $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return TestResponse<JsonResponse>
     */
    private function save(int $id, array $payload): TestResponse
    {
        $hash = $this->send('POST', '/preview', $id, $payload)->assertOk()->json('data.planHash');

        return $this->send('POST', '/apply', $id, $payload + ['planHash' => $hash]);
    }

    public function test_sqlite_view_lifecycle(): void
    {
        $file = storage_path('app/sqlite/dbstudio_it_objects_'.bin2hex(random_bytes(4)).'.sqlite');
        $scratch = new PDO('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $scratch->exec('CREATE TABLE dbs_people (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $scratch->exec("INSERT INTO dbs_people (name) VALUES ('Ada'), ('Grace')");
        $scratch = null;
        $this->cleanup[] = static function () use ($file): void {
            gc_collect_cycles();
            @unlink($file);
        };

        $id = (int) $this->postJson('/api/connections', ['name' => 'IT SQLite', 'type' => 'sqlite', 'file_path' => basename($file)])->assertCreated()->json('data.id');
        $this->postJson("/api/connections/{$id}/connect")->assertOk();

        $this->send('GET', '', $id, [])->assertOk()->assertJsonPath('data.info.kinds', ['view', 'trigger']);

        $created = $this->save($id, ['statement' => 'CREATE VIEW dbs_names AS SELECT name FROM dbs_people'])
            ->assertOk()->assertJsonPath('data.result.status', 'succeeded')->assertJsonPath('data.object.name', 'dbs_names');
        $version = $created->json('data.version');

        $edited = $this->save($id, ['name' => 'dbs_names', 'statement' => 'CREATE VIEW dbs_names AS SELECT name FROM dbs_people WHERE id = 2', 'baseVersion' => $version])
            ->assertOk()->assertJsonPath('data.definition', 'CREATE VIEW dbs_names AS SELECT name FROM dbs_people WHERE id = 2');

        $this->send('POST', '/preview', $id, ['name' => 'dbs_names', 'statement' => 'CREATE VIEW dbs_names AS SELECT 1', 'baseVersion' => $version])
            ->assertStatus(409)->assertJsonPath('error.code', 'schema_stale');
        $this->assertNotSame($version, $edited->json('data.version'));

        $this->send('POST', '/action', $id, ['name' => 'dbs_names', 'action' => 'rename', 'newName' => 'dbs_other'])
            ->assertStatus(422)->assertJsonPath('error.code', 'unsupported_change');

        $this->send('POST', '/maintenance', $id, ['table' => 'dbs_people', 'action' => 'analyze'])
            ->assertOk()->assertJsonCount(1, 'data.messages');

        $this->send('POST', '/action', $id, ['name' => 'dbs_names', 'action' => 'drop', 'confirmName' => 'dbs_names'])
            ->assertOk()->assertJsonPath('data.applied', ['DROP VIEW "main"."dbs_names"']);
        $this->send('GET', '', $id, ['name' => 'dbs_names'])->assertNotFound();
    }

    private function env(string $key): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        return is_string($value) ? $value : '';
    }

    public function test_mariadb_existing_objects_are_saved(): void
    {
        if (! extension_loaded('pdo_mysql') || $this->env('DB_IT_MARIADB_HOST') === '' || $this->env('DB_IT_MARIADB_USERNAME') === '') {
            $this->markTestSkipped('DB_IT_MARIADB_* is not configured in .env.testing.');
        }

        $db = 'dbstudio_it_objects_'.bin2hex(random_bytes(3));
        $admin = new PDO(sprintf('mysql:host=%s;port=%d', $this->env('DB_IT_MARIADB_HOST'), (int) $this->env('DB_IT_MARIADB_PORT')), $this->env('DB_IT_MARIADB_USERNAME'), $this->env('DB_IT_MARIADB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $admin->exec("CREATE DATABASE `{$db}`");
        $this->cleanup[] = static fn () => $admin->exec("DROP DATABASE IF EXISTS `{$db}`");
        $admin->exec("CREATE VIEW `{$db}`.v AS SELECT 1 AS n");
        $admin->exec("CREATE PROCEDURE `{$db}`.p() SELECT 1");
        $admin->exec("CREATE FUNCTION `{$db}`.f() RETURNS INT DETERMINISTIC RETURN 1");

        $id = (int) $this->postJson('/api/connections', [
            'name' => 'IT MariaDB', 'type' => 'mariadb', 'host' => $this->env('DB_IT_MARIADB_HOST'), 'port' => (int) $this->env('DB_IT_MARIADB_PORT'),
            'username' => $this->env('DB_IT_MARIADB_USERNAME'), 'password' => $this->env('DB_IT_MARIADB_PASSWORD'), 'ssl_mode' => 'prefer', 'connect_timeout' => 5,
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/connections/{$id}/connect")->assertOk();

        foreach (['view' => ['v', '1 AS', '2 AS'], 'procedure' => ['p', 'SELECT 1', 'SELECT 2'], 'function' => ['f', 'RETURN 1', 'RETURN 2']] as $kind => [$name, $from, $to]) {
            $location = ['database' => $db, 'kind' => $kind, 'name' => $name, 'lookupName' => $name];
            $read = $this->send('GET', '', $id, $location)->assertOk();
            $statement = str_replace($from, $to, (string) $read->json('data.definition'));
            $this->save($id, $location + ['statement' => $statement, 'baseVersion' => $read->json('data.version')])
                ->assertOk()->assertJsonPath('data.object.name', $name);
            // The engine writes the definition its own way: compare what was changed.
            $this->assertStringContainsString($to, (string) $this->send('GET', '', $id, $location)->assertOk()->json('data.definition'));
        }
    }

    public function test_postgresql_overloaded_function_is_saved(): void
    {
        if (! extension_loaded('pdo_pgsql') || $this->env('DB_IT_PGSQL_HOST') === '' || $this->env('DB_IT_PGSQL_USERNAME') === '') {
            $this->markTestSkipped('DB_IT_PGSQL_* is not configured or pdo_pgsql is not loaded.');
        }

        [$host, $username, $password] = [$this->env('DB_IT_PGSQL_HOST'), $this->env('DB_IT_PGSQL_USERNAME'), $this->env('DB_IT_PGSQL_PASSWORD')];
        $port = (int) ($this->env('DB_IT_PGSQL_PORT') ?: '5432');
        $db = 'dbstudio_it_objects_'.bin2hex(random_bytes(3));
        $open = static fn (string $name): PDO => new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s;connect_timeout=5', $host, $port, $name), $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $admin = $open('postgres');
        $admin->exec("CREATE DATABASE \"{$db}\"");
        $this->cleanup[] = static fn () => $admin->exec("DROP DATABASE IF EXISTS \"{$db}\" WITH (FORCE)");
        $setup = $open($db);
        $setup->exec('CREATE FUNCTION f(a integer) RETURNS integer LANGUAGE sql AS $$ SELECT 1 $$; CREATE FUNCTION f(a text) RETURNS integer LANGUAGE sql AS $$ SELECT 2 $$');
        $row = $setup->query("SELECT 'f(integer)'::regprocedure::oid::text");
        $this->assertNotFalse($row);
        $oid = (string) $row->fetchColumn();
        $row = null;
        $setup = null;

        $id = (int) $this->postJson('/api/connections', [
            'name' => 'IT PostgreSQL', 'type' => 'pgsql', 'host' => $host, 'port' => $port, 'username' => $username, 'password' => $password,
            'database' => 'postgres', 'ssl_mode' => 'prefer', 'connect_timeout' => 5,
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/connections/{$id}/connect")->assertOk();

        $location = ['database' => $db, 'schema' => 'public', 'kind' => 'function', 'name' => 'f', 'lookupName' => $oid];
        $read = $this->send('GET', '', $id, $location)->assertOk();
        $statement = str_replace('SELECT 1', 'SELECT 7', (string) $read->json('data.definition'));
        $this->save($id, $location + ['statement' => $statement, 'baseVersion' => $read->json('data.version')])
            ->assertOk()->assertJsonPath('data.object.lookupName', $oid);
    }
}
