<?php

declare(strict_types=1);

namespace Tests\Integration\Imports;

use App\Enums\Role;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/**
 * Imports end to end against REAL servers: MariaDB (DB_IT_MARIADB_*), PostgreSQL
 * (DB_IT_PGSQL_*, needs pdo_pgsql) and a SQLite file. The file is uploaded in pieces,
 * the real "queue:work exports" command reads and runs it, and the table is read back.
 * Each test creates and drops only its own dbstudio_it_* database or file.
 */
#[Group('integration')]
class ImportApiIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    /** @var list<callable(): mixed> */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('imports');
        $this->user = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->actingAs($this->user);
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

    private function work(): void
    {
        $this->app->forgetScopedInstances();
        $this->assertSame(0, Artisan::call('queue:work', ['connection' => 'exports', '--queue' => 'exports', '--once' => true]));
    }

    /**
     * Upload in two pieces and inspect.
     *
     * @param  array{database: string, schema: string|null, table: string|null}  $target
     * @param  array<string, mixed>  $options
     * @return array{string, array<string, mixed>} The import's id and its inspection.
     */
    private function upload(int $id, string $name, string $format, string $content, array $target, array $options = []): array
    {
        $this->app->forgetScopedInstances();
        $import = (string) $this->postJson("/api/connections/{$id}/imports", ['name' => $name, 'size' => strlen($content), 'format' => $format, 'target' => $target])->assertCreated()->json('data.id');
        $half = intdiv(strlen($content), 2);

        foreach ([[0, substr($content, 0, $half)], [$half, substr($content, $half)]] as [$offset, $piece]) {
            $this->call('PUT', "/api/imports/{$import}/file?offset={$offset}", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $piece)->assertOk();
        }

        $this->postJson("/api/imports/{$import}/inspect", $options)->assertOk();
        $this->work();
        $inspection = $this->getJson("/api/imports/{$import}")->assertOk()->assertJsonPath('data.status', 'ready')->json('data.inspection');
        $this->assertNull($inspection['error'], (string) json_encode($inspection['error']));

        return [$import, $inspection];
    }

    /**
     * @param  array<string, mixed>  $choices
     * @return array<string, mixed> The finished import.
     */
    private function runImport(string $import, array $choices, string $status = 'completed'): array
    {
        $this->app->forgetScopedInstances();
        $this->postJson("/api/imports/{$import}/start", $choices)->assertOk();
        $this->work();
        $row = $this->getJson("/api/imports/{$import}")->assertOk()->json('data');
        $this->assertSame($status, $row['status'], (string) json_encode($row['error']));

        return $row;
    }

    /**
     * @param  list<array{string, string}>  $pairs
     * @param  array<string, mixed>  $choices
     * @return array<string, mixed>
     */
    private static function choices(array $pairs, array $choices = []): array
    {
        return $choices + [
            'mappings' => array_map(static fn (array $pair): array => ['field' => $pair[0], 'column' => $pair[1]], $pairs),
            'newTable' => null, 'duplicates' => 'report', 'key' => null, 'badRows' => 'stop', 'maxBadRows' => 1000, 'dateOrder' => 'iso',
        ];
    }

    /**
     * The same scenario on every engine.
     *
     * @param  array{database: string, schema: string|null}  $place
     * @param  Closure(string): list<array<string, mixed>>  $select
     */
    private function exercise(int $id, array $place, Closure $select): void
    {
        $people = $place + ['table' => 'people'];

        // CSV: an unquoted empty field is NULL, a date in day/month/year order.
        [$import, $inspection] = $this->upload($id, 'people.csv', 'csv', "id;name;born\n2;Ann;29/02/2024\n3;Bob;\n", $people, ['delimiter' => ';']);
        $this->assertSame(['id', 'name', 'born'], array_column($inspection['fields'], 'name'));
        $this->assertSame(['2', 'Ann', '29/02/2024'], $inspection['rows'][0]);
        $row = $this->runImport($import, self::choices([['id', 'id'], ['name', 'name'], ['born', 'born']], ['dateOrder' => 'dmy']));
        $this->assertSame(['read' => 2, 'inserted' => 2, 'updated' => 0, 'kept' => 0, 'bad' => 0], $row['rows']);
        $this->assertSame([[1, 'old', null], [2, 'Ann', '2024-02-29'], [3, 'Bob', null]], array_map(static fn (array $r): array => [(int) $r['id'], $r['name'], $r['born'] === null ? null : substr((string) $r['born'], 0, 10)], $select('SELECT id, name, born FROM people ORDER BY id')));

        // Existing rows updated by key.
        [$import] = $this->upload($id, 'more.json', 'json', '[{"id": 1, "name": "Changed"}, {"id": 4, "name": "Dee"}]', $people);
        $row = $this->runImport($import, self::choices([['id', 'id'], ['name', 'name']], ['duplicates' => 'update', 'key' => ['id']]));
        $this->assertSame([1, 1], [$row['rows']['inserted'], $row['rows']['updated']]);
        $this->assertSame(['Changed', 'Ann', 'Bob', 'Dee'], array_column($select('SELECT name FROM people ORDER BY id'), 'name'));

        // A bad row: nothing is imported, and the row can be downloaded.
        [$import] = $this->upload($id, 'bad.csv', 'csv', "id,name\n5,Eve\nx,Bad\n", $people);
        $row = $this->runImport($import, self::choices([['id', 'id'], ['name', 'name']]), 'failed');
        $this->assertSame(['bad_rows', 0, 1, true], [$row['error']['code'], $row['rows']['inserted'], $row['rows']['bad'], $row['hasRejectedRows']]);
        $this->assertCount(4, $select('SELECT id FROM people'));
        $file = $this->get("/api/imports/{$import}/rejected")->assertOk()->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $file);
        $this->assertSame("id,name,import_error\r\nx,Bad,“x” is not a whole number.\r\n", file_get_contents($file->getFile()->getPathname()));

        // A new table, as the designer's preview showed it.
        [$import, $inspection] = $this->upload($id, 'tags.csv', 'csv', "label,weight\nred,1.5\nblue,\n", $place + ['table' => null]);
        $definition = ['name' => 'tags', 'columns' => array_map(static fn (array $field): array => [
            'name' => $field['name'], 'type' => $field['suggestedType'], 'nullable' => true, 'default' => ['kind' => 'none'],
        ], $inspection['fields'])];
        $this->app->forgetScopedInstances();
        $hash = $this->postJson("/api/connections/{$id}/schema/table/preview", $place + ['table' => null, 'definition' => $definition])->assertOk()->json('data.planHash');
        $this->runImport($import, self::choices([['label', 'label'], ['weight', 'weight']], ['newTable' => ['definition' => $definition, 'planHash' => $hash]]));
        $this->assertSame([['red', 1.5], ['blue', null]], array_map(static fn (array $r): array => [$r['label'], $r['weight'] === null ? null : (float) $r['weight']], $select('SELECT label, weight FROM tags ORDER BY label DESC')));

        // An SQL file.
        [$import, $inspection] = $this->upload($id, 'extra.sql', 'sql', "CREATE TABLE extra (a INT);\nINSERT INTO extra VALUES (1);\nINSERT INTO extra VALUES (2);\n", $place + ['table' => null]);
        $this->assertCount(3, $inspection['statements']);
        $row = $this->runImport($import, []);
        $this->assertSame(3, $row['statementsRun']);
        $this->assertSame([1, 2], array_map(static fn (array $r): int => (int) $r['a'], $select('SELECT a FROM extra ORDER BY a')));

        $this->assertSame([], Storage::disk('imports')->allFiles() === [] ? [] : array_values(array_filter(Storage::disk('imports')->allFiles(), static fn (string $file): bool => ! str_ends_with($file, '.rejected.csv'))));
    }

    /**
     * @return list<string>
     */
    private static function fixture(string $textType, string $dateType): array
    {
        return [
            "CREATE TABLE people (id INT PRIMARY KEY, name {$textType} NOT NULL, born {$dateType} NULL, qty INT NOT NULL DEFAULT 0)",
            "INSERT INTO people (id, name, born, qty) VALUES (1, 'old', NULL, 1)",
        ];
    }

    /**
     * @return Closure(string): list<array<string, mixed>>
     */
    private static function reader(PDO $pdo): Closure
    {
        return static function (string $sql) use ($pdo): array {
            $statement = $pdo->query($sql);

            return $statement === false ? [] : array_values($statement->fetchAll(PDO::FETCH_ASSOC));
        };
    }

    public function test_mariadb(): void
    {
        if (! extension_loaded('pdo_mysql') || $this->env('DB_IT_MARIADB_HOST') === '' || $this->env('DB_IT_MARIADB_USERNAME') === '') {
            $this->markTestSkipped('DB_IT_MARIADB_* is not configured in .env.testing.');
        }

        $db = 'dbstudio_it_import_'.bin2hex(random_bytes(3));
        $admin = new PDO(
            sprintf('mysql:host=%s;port=%d', $this->env('DB_IT_MARIADB_HOST'), (int) $this->env('DB_IT_MARIADB_PORT')),
            $this->env('DB_IT_MARIADB_USERNAME'),
            $this->env('DB_IT_MARIADB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $admin->exec("CREATE DATABASE `{$db}`");
        $this->cleanup[] = static fn () => $admin->exec("DROP DATABASE IF EXISTS `{$db}`");
        $admin->exec("USE `{$db}`");

        foreach (self::fixture('VARCHAR(50)', 'DATE') as $sql) {
            $admin->exec($sql);
        }

        $id = $this->createAndConnect([
            'name' => 'IT MariaDB', 'type' => 'mariadb',
            'host' => $this->env('DB_IT_MARIADB_HOST'), 'port' => (int) $this->env('DB_IT_MARIADB_PORT'),
            'username' => $this->env('DB_IT_MARIADB_USERNAME'), 'password' => $this->env('DB_IT_MARIADB_PASSWORD'),
            'ssl_mode' => 'prefer', 'connect_timeout' => 5,
        ]);

        $this->exercise($id, ['database' => $db, 'schema' => null], self::reader($admin));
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
        $db = 'dbstudio_it_import_'.bin2hex(random_bytes(3));
        $admin = new PDO(sprintf('pgsql:host=%s;port=%d;dbname=postgres;connect_timeout=5', $host, (int) $port), $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $admin->exec("CREATE DATABASE \"{$db}\"");
        $scratch = new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s;connect_timeout=5', $host, (int) $port, $db), $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->cleanup[] = static function () use ($admin, $db): void {
            gc_collect_cycles();
            $admin->exec("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$db}' AND pid <> pg_backend_pid()");
            $admin->exec("DROP DATABASE IF EXISTS \"{$db}\"");
        };

        foreach (self::fixture('text', 'date') as $sql) {
            $scratch->exec($sql);
        }

        $id = $this->createAndConnect([
            'name' => 'IT PostgreSQL', 'type' => 'pgsql', 'host' => $host, 'port' => (int) $port,
            'username' => $username, 'password' => $password, 'database' => 'postgres',
            'ssl_mode' => 'prefer', 'connect_timeout' => 5,
        ]);

        $this->exercise($id, ['database' => $db, 'schema' => 'public'], self::reader($scratch));
    }

    public function test_sqlite(): void
    {
        $file = storage_path('app/sqlite/dbstudio_it_import_'.bin2hex(random_bytes(4)).'.sqlite');
        $scratch = new PDO('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        foreach (self::fixture('TEXT', 'DATE') as $sql) {
            $scratch->exec($sql);
        }

        $this->cleanup[] = static function () use ($file): void {
            gc_collect_cycles();
            @unlink($file);
        };

        $id = $this->createAndConnect(['name' => 'IT SQLite', 'type' => 'sqlite', 'file_path' => basename($file)]);

        $this->exercise($id, ['database' => 'main', 'schema' => null], self::reader($scratch));
    }
}
