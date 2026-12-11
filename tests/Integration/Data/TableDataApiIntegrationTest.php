<?php

declare(strict_types=1);

namespace Tests\Integration\Data;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The table data API end to end against REAL servers: MariaDB (DB_IT_MARIADB_*),
 * PostgreSQL (DB_IT_PGSQL_*, needs pdo_pgsql) and a SQLite file in the allowed
 * directory. Each test creates and drops only its own dbstudio_it_* database or file.
 *
 * Fixture (created per engine): items(id PK, name NOT NULL, note NULL, qty),
 * tags(label, weight) without any key, and the view cheap_items.
 */
#[Group('integration')]
class TableDataApiIntegrationTest extends TestCase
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
     * @param  array<string, mixed>  $location
     * @param  array<string, mixed>  $payload
     * @return TestResponse<JsonResponse>
     */
    private function data(int $id, string $endpoint, array $location, array $payload = []): TestResponse
    {
        // Each request is a fresh scope with its own connection, as in production.
        $this->app->forgetScopedInstances();

        return $this->postJson("/api/connections/{$id}/data/{$endpoint}", $payload + $location);
    }

    /**
     * The same scenario on every engine.
     *
     * @param  array{database: string, schema?: string|null}  $location
     */
    private function exercise(int $id, array $location): void
    {
        $items = $location + ['table' => 'items'];
        $names = fn (array $payload = []): array => array_column((array) $this->data($id, 'rows', $items, $payload)->assertOk()->json('data.rows'), 1);

        // Reading: key order by default, sort, filter, search, paging, exact count.
        $page = $this->data($id, 'rows', $items, ['perPage' => 2])->assertOk()
            ->assertJsonPath('data.key', ['id'])
            ->assertJsonPath('data.editing', ['insert' => true, 'update' => true, 'delete' => true, 'reason' => null])
            ->assertJsonPath('data.hasMore', true);
        $this->assertSame(['id', 'name', 'note', 'qty'], array_column((array) $page->json('data.columns'), 'name'));
        $this->assertSame([[1, 'apple', null, 5], [2, 'Banana', 'ripe', 12]], $page->json('data.rows'));
        $this->assertSame(['cherry'], $names(['page' => 2, 'perPage' => 2]));
        $this->assertSame(['cherry', 'Banana', 'apple'], $names(['sort' => [['column' => 'id', 'direction' => 'desc']]]));
        $this->assertSame(['apple', 'Banana'], $names(['filter' => ['conditions' => [['column' => 'name', 'operator' => 'contains', 'value' => 'A']]]]));
        $this->assertSame(['Banana', 'cherry'], $names(['filter' => ['conditions' => [['column' => 'qty', 'operator' => 'gte', 'value' => '10']]]]));
        $this->assertSame(['Banana'], $names(['search' => 'RIPE']));
        $this->data($id, 'count', $items, ['filter' => ['conditions' => [['column' => 'note', 'operator' => 'is_null']]]])
            ->assertOk()->assertJsonPath('data.total', 2);

        // Preview, then apply: new row (empty string kept), edit, delete — in one transaction.
        $changes = [
            ['type' => 'insert', 'values' => ['id' => 4, 'name' => "d'Artagnan", 'note' => '']],
            ['type' => 'update', 'key' => ['id' => 2], 'values' => ['note' => '  spaced ', 'qty' => '13']],
            ['type' => 'delete', 'key' => ['id' => 3]],
        ];
        $preview = $this->data($id, 'changes', $items, ['dryRun' => true, 'changes' => $changes])->assertOk()->json('data.preview');
        $this->assertCount(3, $preview);
        $this->assertStringStartsWith('INSERT INTO ', $preview[0]);
        $this->assertSame(['apple', 'Banana', 'cherry'], $names(), 'A preview changes nothing.');

        $this->data($id, 'changes', $items, ['changes' => $changes])->assertOk()
            ->assertJson(['data' => ['inserted' => 1, 'updated' => 1, 'deleted' => 1]]);
        $this->assertSame(
            [[1, 'apple', null, 5], [2, 'Banana', '  spaced ', 13], [4, "d'Artagnan", '', 0]],
            $this->data($id, 'rows', $items)->json('data.rows'),
        );

        // Saving the same value again is fine (MySQL reports 0 changed rows).
        $this->data($id, 'changes', $items, ['changes' => [['type' => 'update', 'key' => ['id' => 1], 'values' => ['qty' => '5']]]])
            ->assertOk()->assertJsonPath('data.updated', 1);

        // A row that is gone, or a constraint error: nothing of the set stays applied.
        $this->data($id, 'changes', $items, ['changes' => [
            ['type' => 'update', 'key' => ['id' => 1], 'values' => ['note' => 'lost']],
            ['type' => 'delete', 'key' => ['id' => 99]],
        ]])->assertUnprocessable()->assertJsonPath('error.code', 'row_not_found')->assertJsonPath('error.index', 1);
        $this->data($id, 'changes', $items, ['changes' => [
            ['type' => 'update', 'key' => ['id' => 1], 'values' => ['note' => 'lost']],
            ['type' => 'insert', 'values' => ['id' => 2, 'name' => 'duplicate']],
        ]])->assertUnprocessable()->assertJsonPath('error.index', 1);
        $this->data($id, 'changes', $items, ['changes' => [['type' => 'update', 'key' => ['id' => 1], 'values' => ['name' => null]]]])
            ->assertUnprocessable()->assertJsonPath('error.index', 0);
        $this->assertSame([[1, 'apple', null, 5]], $this->data($id, 'rows', $items, ['perPage' => 1])->json('data.rows'));

        // Without a key: rows can be added, not edited.
        $tags = $location + ['table' => 'tags'];
        $this->data($id, 'rows', $tags)->assertOk()->assertJsonPath('data.key', null)->assertJsonPath('data.editing.update', false);
        $this->data($id, 'changes', $tags, ['changes' => [['type' => 'insert', 'values' => ['label' => 'x']]]])->assertOk();
        $this->data($id, 'changes', $tags, ['changes' => [['type' => 'delete', 'key' => ['label' => 'x']]]])
            ->assertUnprocessable()->assertJsonPath('error.code', 'editing_not_allowed');
        $this->assertCount(3, (array) $this->data($id, 'rows', $tags)->json('data.rows'));

        // Views are read-only here.
        $this->data($id, 'rows', $location + ['table' => 'cheap_items'])->assertOk()
            ->assertJsonPath('data.table.kind', 'view')
            ->assertJsonPath('data.editing.insert', false);
    }

    /**
     * @return list<string>
     */
    private static function fixture(string $idType, string $textType): array
    {
        return [
            "CREATE TABLE items (id {$idType} PRIMARY KEY, name {$textType} NOT NULL, note {$textType} NULL, qty INT NOT NULL DEFAULT 0)",
            "INSERT INTO items (id, name, note, qty) VALUES (1, 'apple', NULL, 5), (2, 'Banana', 'ripe', 12), (3, 'cherry', NULL, 30)",
            "CREATE TABLE tags (label {$textType} NULL, weight INT NULL)",
            "INSERT INTO tags (label, weight) VALUES ('a', 1), ('a', 1)",
            'CREATE VIEW cheap_items AS SELECT id, name FROM items WHERE qty < 10',
        ];
    }

    public function test_mariadb(): void
    {
        if (! extension_loaded('pdo_mysql') || $this->env('DB_IT_MARIADB_HOST') === '' || $this->env('DB_IT_MARIADB_USERNAME') === '') {
            $this->markTestSkipped('DB_IT_MARIADB_* is not configured in .env.testing.');
        }

        $db = 'dbstudio_it_data_'.bin2hex(random_bytes(3));
        $admin = new PDO(
            sprintf('mysql:host=%s;port=%d', $this->env('DB_IT_MARIADB_HOST'), (int) $this->env('DB_IT_MARIADB_PORT')),
            $this->env('DB_IT_MARIADB_USERNAME'),
            $this->env('DB_IT_MARIADB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $admin->exec("CREATE DATABASE `{$db}`");
        $this->cleanup[] = static fn () => $admin->exec("DROP DATABASE IF EXISTS `{$db}`");
        $admin->exec("USE `{$db}`");

        foreach (self::fixture('INT', 'VARCHAR(50)') as $sql) {
            $admin->exec($sql);
        }

        $id = $this->createAndConnect([
            'name' => 'IT MariaDB', 'type' => 'mariadb',
            'host' => $this->env('DB_IT_MARIADB_HOST'), 'port' => (int) $this->env('DB_IT_MARIADB_PORT'),
            'username' => $this->env('DB_IT_MARIADB_USERNAME'), 'password' => $this->env('DB_IT_MARIADB_PASSWORD'),
            'ssl_mode' => 'prefer', 'connect_timeout' => 5,
        ]);

        $this->exercise($id, ['database' => $db]);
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
        $db = 'dbstudio_it_data_'.bin2hex(random_bytes(3));
        $admin = new PDO(sprintf('pgsql:host=%s;port=%d;dbname=postgres;connect_timeout=5', $host, (int) $port), $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $admin->exec("CREATE DATABASE \"{$db}\"");
        $this->cleanup[] = static function () use ($admin, $db): void {
            $admin->exec("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$db}' AND pid <> pg_backend_pid()");
            $admin->exec("DROP DATABASE IF EXISTS \"{$db}\"");
        };

        $scratch = new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s;connect_timeout=5', $host, (int) $port, $db), $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        foreach (self::fixture('int', 'text') as $sql) {
            $scratch->exec($sql);
        }

        $scratch = null;

        $id = $this->createAndConnect([
            'name' => 'IT PostgreSQL', 'type' => 'pgsql', 'host' => $host, 'port' => (int) $port,
            'username' => $username, 'password' => $password, 'database' => 'postgres',
            'ssl_mode' => 'prefer', 'connect_timeout' => 5,
        ]);

        $this->exercise($id, ['database' => $db, 'schema' => 'public']);
    }

    public function test_sqlite(): void
    {
        $file = storage_path('app/sqlite/dbstudio_it_data_'.bin2hex(random_bytes(4)).'.sqlite');
        $scratch = new PDO('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        foreach (self::fixture('INTEGER', 'TEXT') as $sql) {
            $scratch->exec($sql);
        }

        $scratch = null;
        $this->cleanup[] = static function () use ($file): void {
            gc_collect_cycles();
            @unlink($file);
        };

        $id = $this->createAndConnect(['name' => 'IT SQLite', 'type' => 'sqlite', 'file_path' => basename($file)]);

        $this->exercise($id, ['database' => 'main']);
    }
}
