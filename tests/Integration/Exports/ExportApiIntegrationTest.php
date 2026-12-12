<?php

declare(strict_types=1);

namespace Tests\Integration\Exports;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;
use ZipArchive;

/**
 * Exports end to end against REAL servers: MariaDB (DB_IT_MARIADB_*), PostgreSQL
 * (DB_IT_PGSQL_*, needs pdo_pgsql) and a SQLite file. The request queues a job, the
 * real "queue:work exports" command runs it, and the file is downloaded and compared.
 * Each test creates and drops only its own dbstudio_it_* database or file.
 */
#[Group('integration')]
class ExportApiIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    /** @var list<callable(): mixed> */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('exports');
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
     * Create, run by a worker, and download.
     *
     * @param  array<string, mixed>  $payload
     */
    private function export(int $id, array $payload, string $status = 'completed'): string
    {
        $this->app->forgetScopedInstances();
        $export = (string) $this->postJson("/api/connections/{$id}/exports", $payload)->assertCreated()->json('data.id');
        $this->assertSame(0, Artisan::call('queue:work', ['connection' => 'exports', '--queue' => 'exports', '--once' => true]));
        $row = $this->getJson('/api/exports')->assertOk()->assertJsonPath('worker.status', 'online')->assertJsonPath('data.0.id', $export);
        $this->assertSame($status, $row->json('data.0.status'), (string) json_encode($row->json('data.0.error')));

        if ($status !== 'completed') {
            return (string) $row->json('data.0.error.message');
        }

        $file = $this->get("/api/exports/{$export}/download")->assertOk()->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $file);
        $content = (string) file_get_contents($file->getFile()->getPathname());
        $this->assertSame(strlen($content), $row->json('data.0.bytesWritten'));
        $this->deleteJson("/api/exports/{$export}")->assertNoContent();

        return $content;
    }

    /**
     * The same scenario on every engine.
     *
     * @param  array{database: string, schema?: string|null}  $location
     */
    private function exercise(int $id, array $location): void
    {
        $items = ['kind' => 'table', 'table' => 'items'];
        $this->assertSame(
            "id,name,note,qty\r\n1,apple,,5\r\n2,Banana,ripe,12\r\n3,cherry,,30\r\n",
            $this->export($id, $location + ['format' => 'csv', 'source' => $items]),
        );
        $this->assertSame(
            '[{"name":"cherry","qty":30},{"name":"Banana","qty":12}]',
            (string) preg_replace('/\s+/', '', $this->export($id, $location + ['format' => 'json', 'source' => $items + [
                'columns' => ['name', 'qty'],
                'sort' => [['column' => 'id', 'direction' => 'desc']],
                'filter' => ['conditions' => [['column' => 'qty', 'operator' => 'gte', 'value' => '10']]],
            ]])),
        );
        $this->assertSame(
            "id\tname\tnote\tqty\n1\tapple\t\\N\t5\n3\tcherry\t\\N\t30\n",
            str_replace("\r\n", "\n", $this->export($id, $location + ['format' => 'txt', 'source' => ['kind' => 'rows', 'table' => 'items', 'keys' => [['id' => 1], ['id' => 3]], 'sort' => [['column' => 'id', 'direction' => 'asc']]]])),
        );
        $this->assertSame(
            "n\r\n47\r\n",
            $this->export($id, ['database' => $location['database'], 'format' => 'csv', 'source' => ['kind' => 'query', 'sql' => 'SELECT SUM(qty) AS n FROM items;']]),
        );

        $sql = $this->export($id, $location + ['format' => 'sql', 'source' => ['kind' => 'tables', 'tables' => ['tags', 'items']]]);
        $this->assertSame(2, substr_count($sql, 'INSERT INTO'));
        $this->assertStringContainsString("(2, 'Banana', 'ripe', 12)", $sql);

        // Nothing can be changed through an export.
        $this->export($id, ['database' => $location['database'], 'format' => 'csv', 'source' => ['kind' => 'query', 'sql' => 'DELETE FROM items']], 'failed');
        $this->assertStringContainsString('3,cherry', $this->export($id, $location + ['format' => 'csv', 'source' => $items]));

        if (extension_loaded('zip')) {
            $path = (string) tempnam(sys_get_temp_dir(), 'dbs');
            file_put_contents($path, $this->export($id, $location + ['format' => 'csv', 'source' => ['kind' => 'tables', 'tables' => ['tags', 'items']]]));
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            $this->assertSame("label,weight\r\na,1\r\na,1\r\n", $zip->getFromName('tags.csv'));
            $this->assertStringContainsString('2,Banana,ripe,12', (string) $zip->getFromName('items.csv'));
            $zip->close();
            unlink($path);
        }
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

        $db = 'dbstudio_it_export_'.bin2hex(random_bytes(3));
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
        $db = 'dbstudio_it_export_'.bin2hex(random_bytes(3));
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
        $file = storage_path('app/sqlite/dbstudio_it_export_'.bin2hex(random_bytes(4)).'.sqlite');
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
