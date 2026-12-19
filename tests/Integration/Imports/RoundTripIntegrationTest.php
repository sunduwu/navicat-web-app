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
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * What 7A exports, 7B imports back, unchanged, on REAL servers: MariaDB (DB_IT_MARIADB_*),
 * PostgreSQL (DB_IT_PGSQL_*, needs pdo_pgsql) and a SQLite file. Every format goes through
 * the API and the real "queue:work exports" command. Also: an SQL export restored into a
 * second scratch database, 300,000 rows with flat memory, and (MariaDB, DB_IT_MYSQLDUMP or
 * mysqldump on the PATH) a mysqldump file with a trigger and a routine.
 * Each test creates and drops only its own dbstudio_it_* databases or files.
 */
#[Group('integration')]
class RoundTripIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const BIG_ROWS = 300_000;

    private User $user;

    /** @var list<callable(): mixed> */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('exports');
        Storage::fake('imports');
        config(['database-connections.imports.timeout_seconds' => 3600]);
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
     * @param  array<string, mixed>  $payload
     */
    private function export(int $id, array $payload): string
    {
        $this->app->forgetScopedInstances();
        $export = (string) $this->postJson("/api/connections/{$id}/exports", $payload)->assertCreated()->json('data.id');
        $this->work();
        $row = $this->getJson('/api/exports')->assertOk()->json('data.0');
        $this->assertSame('completed', $row['status'], (string) json_encode($row['error']));
        $file = $this->get("/api/exports/{$export}/download")->assertOk()->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $file);
        $content = (string) file_get_contents($file->getFile()->getPathname());
        $this->deleteJson("/api/exports/{$export}")->assertNoContent();

        return $content;
    }

    /**
     * Upload, read, map every field to the column of the same name, run.
     *
     * @param  array{database: string, schema: string|null, table: string|null}  $target
     * @param  array<string, mixed>  $reader
     * @return array<string, mixed> The finished import.
     */
    private function import(int $id, string $name, string $format, string $content, array $target, array $reader = [], string $status = 'completed'): array
    {
        $this->app->forgetScopedInstances();
        $import = (string) $this->postJson("/api/connections/{$id}/imports", ['name' => $name, 'size' => strlen($content), 'format' => $format, 'target' => $target])->assertCreated()->json('data.id');
        $piece = 4 * 1024 * 1024;

        for ($offset = 0; $offset < strlen($content); $offset += $piece) {
            $this->call('PUT', "/api/imports/{$import}/file?offset={$offset}", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], substr($content, $offset, $piece))->assertOk();
        }

        $this->postJson("/api/imports/{$import}/inspect", $reader)->assertOk();
        $this->work();
        $inspection = $this->getJson("/api/imports/{$import}")->assertOk()->assertJsonPath('data.status', 'ready')->json('data.inspection');
        $this->assertNull($inspection['error'], $name.': '.json_encode($inspection['error']));

        $choices = $format === 'sql' ? [] : [
            'mappings' => array_map(static fn (array $field): array => ['field' => $field['name'], 'column' => $field['name']], $inspection['fields']),
            'newTable' => null, 'duplicates' => 'report', 'key' => null, 'badRows' => 'stop', 'maxBadRows' => 1000, 'dateOrder' => 'iso',
        ];
        $this->app->forgetScopedInstances();
        $this->postJson("/api/imports/{$import}/start", $choices)->assertOk();
        $this->work();
        $row = $this->getJson("/api/imports/{$import}")->assertOk()->json('data');
        $this->assertSame($status, $row['status'], $name.': '.json_encode($row['error']).' '.json_encode($row['badRows']));
        $this->deleteJson("/api/imports/{$import}")->assertNoContent();

        return $row;
    }

    /**
     * Every format into an empty copy, compared with the source each time.
     *
     * @param  array{database: string, schema: string|null}  $place
     * @param  Closure(string): list<array<string, mixed>>  $select
     * @param  Closure(string): mixed  $exec
     */
    private function roundTrip(int $id, array $place, Closure $select, Closure $exec): void
    {
        $source = $select('SELECT * FROM src ORDER BY id');
        $this->assertCount(4, $source);
        $formats = [
            'csv' => [['header' => true, 'encoding' => 'utf-8', 'delimiter' => ',', 'nullText' => '', 'protectFormulas' => true], ['undoFormulaProtection' => true]],
            'txt' => [['header' => true, 'encoding' => 'utf-16le'], ['encoding' => 'utf-16le']],
            'json' => [['layout' => 'array'], []],
            'xml' => [[], []],
        ];

        if (extension_loaded('zip')) {
            $formats['xlsx'] = [['header' => true], []];
        }

        foreach ($formats as $format => [$writeOptions, $readOptions]) {
            $exec('DELETE FROM dst');
            $file = $this->export($id, $place + ['format' => $format, 'source' => ['kind' => 'table', 'table' => 'src'], 'options' => $writeOptions]);
            $row = $this->import($id, "src.{$format}", $format, $file, $place + ['table' => 'dst'], $readOptions);

            $this->assertSame(4, $row['rows']['inserted'], $format);
            $this->assertSame($source, $select('SELECT * FROM dst ORDER BY id'), $format);
        }
    }

    /**
     * @param  array{database: string, schema: string|null}  $place
     * @param  Closure(string): list<array<string, mixed>>  $select
     */
    private function manyRows(int $id, array $place, Closure $select): void
    {
        $csv = "id,code,note\n";

        for ($i = 1; $i <= self::BIG_ROWS; $i++) {
            $csv .= $i.',c'.$i.",row number {$i}\n";
        }

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $started = microtime(true);
        $row = $this->import($id, 'many.csv', 'csv', $csv, $place + ['table' => 'many']);
        $seconds = microtime(true) - $started;
        $growth = memory_get_peak_usage() - $before;

        $this->assertSame(self::BIG_ROWS, $row['rows']['inserted']);
        $this->assertSame([['n' => self::BIG_ROWS]], array_map(static fn (array $r): array => ['n' => (int) $r['n']], $select('SELECT COUNT(*) AS n FROM many')));
        // The file itself (about 8 MB) is held by this test, not by the import.
        $this->assertLessThan(32 * 1024 * 1024 + strlen($csv) * 2, $growth, 'Memory grew by '.number_format($growth).' bytes.');
        fwrite(STDERR, sprintf("\n[%s] %s rows imported in %.1f s, peak memory growth %.1f MB\n", $this->name(), number_format(self::BIG_ROWS), $seconds, $growth / 1048576));
    }

    /**
     * @return list<string>
     */
    private static function fixture(string $engine): array
    {
        [$int, $text, $decimal, $double, $bool, $date, $datetime, $blob] = match ($engine) {
            'mysql' => ['INT', 'VARCHAR(100)', 'DECIMAL(12,2)', 'DOUBLE', 'TINYINT(1)', 'DATE', 'DATETIME', 'BLOB'],
            'pgsql' => ['int', 'text', 'numeric(12,2)', 'double precision', 'boolean', 'date', 'timestamp', 'bytea'],
            default => ['INTEGER', 'TEXT', 'DECIMAL(12,2)', 'REAL', 'BOOLEAN', 'DATE', 'DATETIME', 'BLOB'],
        };
        $columns = "id {$int} PRIMARY KEY, code {$text} NOT NULL, amount {$decimal} NULL, ratio {$double} NULL, flag {$bool} NULL, day {$date} NULL, at {$datetime} NULL, note {$text} NULL, data {$blob} NULL";
        [$true, $false] = $engine === 'pgsql' ? ['TRUE', 'FALSE'] : ['1', '0'];
        $bytes = match ($engine) {
            'pgsql' => "'\\x00ff10'::bytea",
            default => "X'00FF10'",
        };

        return [
            "CREATE TABLE src ({$columns})",
            "CREATE TABLE dst ({$columns})",
            "CREATE TABLE many (id {$int} PRIMARY KEY, code {$text} NOT NULL, note {$text} NULL)",
            "INSERT INTO src (id, code, amount, ratio, flag, day, at, note, data) VALUES
                (1, 'a', 12.50, 0.25, {$true}, '2024-02-29', '2024-02-29 13:45:00', 'comma, \"quote\" and
new line', {$bytes}),
                (2, '=1+1', -0.01, -1.5, {$false}, '1999-12-31', '1999-12-31 23:59:59', 'José ☕ 漢字', NULL),
                (3, '00123', NULL, NULL, NULL, NULL, NULL, '', NULL),
                (4, 'N', 9999999999.99, 1e10, NULL, NULL, NULL, NULL, NULL)",
        ];
    }

    /**
     * @return Closure(string): list<array<string, mixed>>
     */
    private static function reader(PDO $pdo): Closure
    {
        return static function (string $sql) use ($pdo): array {
            $statement = $pdo->query($sql);
            $rows = $statement === false ? [] : $statement->fetchAll(PDO::FETCH_ASSOC);

            // PostgreSQL bytea comes as a stream.
            return array_values(array_map(static fn (array $row): array => array_map(static fn (mixed $value): mixed => is_resource($value) ? stream_get_contents($value) : $value, $row), $rows));
        };
    }

    private function mariaDbAdmin(): PDO
    {
        if (! extension_loaded('pdo_mysql') || $this->env('DB_IT_MARIADB_HOST') === '' || $this->env('DB_IT_MARIADB_USERNAME') === '') {
            $this->markTestSkipped('DB_IT_MARIADB_* is not configured in .env.testing.');
        }

        return new PDO(
            sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $this->env('DB_IT_MARIADB_HOST'), (int) $this->env('DB_IT_MARIADB_PORT')),
            $this->env('DB_IT_MARIADB_USERNAME'),
            $this->env('DB_IT_MARIADB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    private function mariaDbDatabase(PDO $admin): string
    {
        $db = 'dbstudio_it_roundtrip_'.bin2hex(random_bytes(3));
        $admin->exec("CREATE DATABASE `{$db}` CHARACTER SET utf8mb4");
        $this->cleanup[] = static fn () => $admin->exec("DROP DATABASE IF EXISTS `{$db}`");

        return $db;
    }

    private function mariaDbConnection(): int
    {
        return $this->createAndConnect([
            'name' => 'IT MariaDB', 'type' => 'mariadb',
            'host' => $this->env('DB_IT_MARIADB_HOST'), 'port' => (int) $this->env('DB_IT_MARIADB_PORT'),
            'username' => $this->env('DB_IT_MARIADB_USERNAME'), 'password' => $this->env('DB_IT_MARIADB_PASSWORD'),
            'ssl_mode' => 'prefer', 'connect_timeout' => 5,
        ]);
    }

    public function test_mariadb(): void
    {
        $admin = $this->mariaDbAdmin();
        $db = $this->mariaDbDatabase($admin);
        $copy = $this->mariaDbDatabase($admin);
        $admin->exec("USE `{$db}`");

        foreach (self::fixture('mysql') as $sql) {
            $admin->exec($sql);
        }

        $id = $this->mariaDbConnection();
        $select = self::reader($admin);
        $this->roundTrip($id, ['database' => $db, 'schema' => null], $select, static fn (string $sql) => $admin->exec($sql));

        // The SQL export restored into another database.
        $sql = $this->export($id, ['database' => $db, 'format' => 'sql', 'source' => ['kind' => 'tables', 'tables' => ['src']], 'options' => ['content' => 'structure_and_data', 'dropTables' => false]]);
        $this->import($id, 'src.sql', 'sql', $sql, ['database' => $copy, 'schema' => null, 'table' => null]);
        $this->assertSame($select("SELECT * FROM `{$db}`.src ORDER BY id"), $select("SELECT * FROM `{$copy}`.src ORDER BY id"));

        $this->manyRows($id, ['database' => $db, 'schema' => null], $select);
    }

    public function test_mariadb_restores_a_mysqldump_file(): void
    {
        $dump = $this->env('DB_IT_MYSQLDUMP') !== '' ? $this->env('DB_IT_MYSQLDUMP') : (new ExecutableFinder)->find('mysqldump');

        if ($dump === null || ! is_file($dump)) {
            $this->markTestSkipped('mysqldump was not found: set DB_IT_MYSQLDUMP in .env.testing.');
        }

        $admin = $this->mariaDbAdmin();
        $db = $this->mariaDbDatabase($admin);
        $copy = $this->mariaDbDatabase($admin);
        $admin->exec("USE `{$db}`");
        $admin->exec('CREATE TABLE items (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, qty INT NOT NULL DEFAULT 0)');
        $admin->exec('CREATE TABLE log (id INT AUTO_INCREMENT PRIMARY KEY, item INT NOT NULL)');
        $admin->exec('CREATE TRIGGER items_log AFTER INSERT ON items FOR EACH ROW INSERT INTO log (item) VALUES (NEW.id)');
        $admin->exec("CREATE PROCEDURE add_item(IN p_id INT, IN p_name VARCHAR(50))\nBEGIN\n  INSERT INTO items (id, name) VALUES (p_id, p_name);\n  SELECT COUNT(*) INTO @n FROM items;\nEND");
        $admin->exec("INSERT INTO items (id, name, qty) VALUES (1, 'it''s; a \"test\"', 3), (2, 'two', 0)");

        // The password goes through the environment of mysqldump, never its command line.
        $process = new Process([$dump, '--host='.$this->env('DB_IT_MARIADB_HOST'), '--port='.$this->env('DB_IT_MARIADB_PORT'), '--user='.$this->env('DB_IT_MARIADB_USERNAME'), '--routines', '--triggers', '--skip-comments', $db], null, ['MYSQL_PWD' => $this->env('DB_IT_MARIADB_PASSWORD')], null, 120);
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'mysqldump failed with exit code '.$process->getExitCode());
        $file = $process->getOutput();
        $this->assertStringContainsString('DELIMITER ;;', $file);

        $id = $this->mariaDbConnection();
        $row = $this->import($id, 'dump.sql', 'sql', $file, ['database' => $copy, 'schema' => null, 'table' => null]);
        $this->assertGreaterThan(5, $row['statementsRun']);

        $select = self::reader($admin);
        $this->assertSame($select("SELECT * FROM `{$db}`.items ORDER BY id"), $select("SELECT * FROM `{$copy}`.items ORDER BY id"));
        $this->assertSame($select("SELECT * FROM `{$db}`.log ORDER BY id"), $select("SELECT * FROM `{$copy}`.log ORDER BY id"));
        $admin->exec("USE `{$copy}`");
        $admin->exec("CALL add_item(3, 'three')");
        $this->assertSame([['n' => 3]], array_map(static fn (array $r): array => ['n' => (int) $r['n']], $select('SELECT COUNT(*) AS n FROM log')));
    }

    public function test_postgresql(): void
    {
        if (! extension_loaded('pdo_pgsql') || $this->env('DB_IT_PGSQL_HOST') === '' || $this->env('DB_IT_PGSQL_USERNAME') === '') {
            $this->markTestSkipped('DB_IT_PGSQL_* is not configured or pdo_pgsql is not loaded.');
        }

        $host = $this->env('DB_IT_PGSQL_HOST');
        $port = (int) ($this->env('DB_IT_PGSQL_PORT') !== '' ? $this->env('DB_IT_PGSQL_PORT') : '5432');
        $username = $this->env('DB_IT_PGSQL_USERNAME');
        $password = $this->env('DB_IT_PGSQL_PASSWORD');
        $admin = new PDO(sprintf('pgsql:host=%s;port=%d;dbname=postgres;connect_timeout=5', $host, $port), $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $databases = [];

        foreach (['db', 'copy'] as $which) {
            $databases[$which] = 'dbstudio_it_roundtrip_'.bin2hex(random_bytes(3));
            $admin->exec("CREATE DATABASE \"{$databases[$which]}\" ENCODING 'UTF8' TEMPLATE template0");
        }

        $this->cleanup[] = static function () use ($admin, $databases): void {
            gc_collect_cycles();

            foreach ($databases as $name) {
                $admin->exec("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$name}' AND pid <> pg_backend_pid()");
                $admin->exec("DROP DATABASE IF EXISTS \"{$name}\"");
            }
        };
        $open = static fn (string $name): PDO => new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s;connect_timeout=5', $host, $port, $name), $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $scratch = $open($databases['db']);

        foreach (self::fixture('pgsql') as $sql) {
            $scratch->exec($sql);
        }

        $id = $this->createAndConnect([
            'name' => 'IT PostgreSQL', 'type' => 'pgsql', 'host' => $host, 'port' => $port,
            'username' => $username, 'password' => $password, 'database' => 'postgres',
            'ssl_mode' => 'prefer', 'connect_timeout' => 5,
        ]);
        $place = ['database' => $databases['db'], 'schema' => 'public'];
        $select = self::reader($scratch);
        $this->roundTrip($id, $place, $select, static fn (string $sql) => $scratch->exec($sql));

        $sql = $this->export($id, $place + ['format' => 'sql', 'source' => ['kind' => 'tables', 'tables' => ['src']], 'options' => ['content' => 'structure_and_data', 'dropTables' => false]]);
        $this->import($id, 'src.sql', 'sql', $sql, ['database' => $databases['copy'], 'schema' => 'public', 'table' => null]);
        $this->assertSame($select('SELECT * FROM src ORDER BY id'), self::reader($open($databases['copy']))('SELECT * FROM src ORDER BY id'));

        $this->manyRows($id, $place, $select);
    }

    public function test_cockroachdb(): void
    {
        if (! extension_loaded('pdo_pgsql') || $this->env('DB_IT_COCKROACH_HOST') === '' || $this->env('DB_IT_COCKROACH_USERNAME') === '') {
            $this->markTestSkipped('DB_IT_COCKROACH_* is not configured or pdo_pgsql is not loaded.');
        }

        $host = $this->env('DB_IT_COCKROACH_HOST');
        $port = (int) ($this->env('DB_IT_COCKROACH_PORT') !== '' ? $this->env('DB_IT_COCKROACH_PORT') : '26257');
        $username = $this->env('DB_IT_COCKROACH_USERNAME');
        $password = $this->env('DB_IT_COCKROACH_PASSWORD');
        $open = static fn (string $name): PDO => new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=require;connect_timeout=5', $host, $port, $name), $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $admin = $open('defaultdb');
        $databases = [];

        foreach (['db', 'copy'] as $which) {
            $databases[$which] = 'dbstudio_it_roundtrip_'.bin2hex(random_bytes(3));
            $admin->exec("CREATE DATABASE \"{$databases[$which]}\"");
        }

        $this->cleanup[] = static function () use ($admin, $databases): void {
            gc_collect_cycles();

            foreach ($databases as $name) {
                $admin->exec("DROP DATABASE IF EXISTS \"{$name}\" CASCADE");
            }
        };
        $scratch = $open($databases['db']);

        foreach (self::fixture('pgsql') as $sql) {
            $scratch->exec($sql);
        }

        $id = $this->createAndConnect([
            'name' => 'IT CockroachDB', 'type' => 'cockroachdb', 'host' => $host, 'port' => $port,
            'username' => $username, 'password' => $password, 'database' => 'defaultdb',
            'ssl_mode' => 'require', 'connect_timeout' => 5,
        ]);
        $place = ['database' => $databases['db'], 'schema' => 'public'];
        $select = self::reader($scratch);
        $this->roundTrip($id, $place, $select, static fn (string $sql) => $scratch->exec($sql));

        $sql = $this->export($id, $place + ['format' => 'sql', 'source' => ['kind' => 'tables', 'tables' => ['src']], 'options' => ['content' => 'structure_and_data', 'dropTables' => false]]);
        $this->import($id, 'src.sql', 'sql', $sql, ['database' => $databases['copy'], 'schema' => 'public', 'table' => null]);
        $this->assertSame($select('SELECT * FROM src ORDER BY id'), self::reader($open($databases['copy']))('SELECT * FROM src ORDER BY id'));

        $this->manyRows($id, $place, $select);
    }

    public function test_sql_server(): void
    {
        if (! extension_loaded('pdo_sqlsrv') || $this->env('DB_IT_SQLSRV_HOST') === '' || $this->env('DB_IT_SQLSRV_USERNAME') === '') {
            $this->markTestSkipped('DB_IT_SQLSRV_* is not configured or pdo_sqlsrv is not loaded.');
        }

        $host = $this->env('DB_IT_SQLSRV_HOST');
        $port = (int) ($this->env('DB_IT_SQLSRV_PORT') !== '' ? $this->env('DB_IT_SQLSRV_PORT') : '1433');
        $username = $this->env('DB_IT_SQLSRV_USERNAME');
        $password = $this->env('DB_IT_SQLSRV_PASSWORD');
        $open = static fn (string $name): PDO => new PDO(
            sprintf('sqlsrv:Server=tcp:%s,%d;Database=%s;Encrypt=yes;TrustServerCertificate=yes;LoginTimeout=5', $host, $port, $name),
            $username,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $admin = $open('master');
        $databases = [];

        foreach (['db', 'copy'] as $which) {
            $databases[$which] = 'dbstudio_it_roundtrip_'.bin2hex(random_bytes(3));
            $admin->exec("CREATE DATABASE [{$databases[$which]}]");
        }

        $this->cleanup[] = static function () use ($admin, $databases): void {
            gc_collect_cycles();

            foreach ($databases as $name) {
                $admin->exec("IF DB_ID(N'{$name}') IS NOT NULL BEGIN ALTER DATABASE [{$name}] SET SINGLE_USER WITH ROLLBACK IMMEDIATE; DROP DATABASE [{$name}]; END");
            }
        };
        $scratch = $open($databases['db']);
        $columns = 'id int PRIMARY KEY, code nvarchar(100) NOT NULL, amount decimal(12,2) NULL, ratio float NULL, flag bit NULL, day date NULL, at datetime2(0) NULL, note nvarchar(max) NULL, data varbinary(max) NULL';

        foreach ([
            "CREATE TABLE src ({$columns})",
            "CREATE TABLE dst ({$columns})",
            'CREATE TABLE many (id int PRIMARY KEY, code nvarchar(100) NOT NULL, note nvarchar(max) NULL)',
            "INSERT INTO src (id, code, amount, ratio, flag, day, at, note, data) VALUES
                (1, N'a', 12.50, 0.25, 1, '2024-02-29', '2024-02-29 13:45:00', N'comma, \"quote\" and
new line', 0x00FF10),
                (2, N'=1+1', -0.01, -1.5, 0, '1999-12-31', '1999-12-31 23:59:59', N'José ☕ 漢字', NULL),
                (3, N'00123', NULL, NULL, NULL, NULL, NULL, N'', NULL),
                (4, N'N', 9999999999.99, 1e10, NULL, NULL, NULL, NULL, NULL)",
        ] as $sql) {
            $scratch->exec($sql);
        }

        $id = $this->createAndConnect([
            'name' => 'IT SQL Server', 'type' => 'sqlsrv', 'host' => $host, 'port' => $port,
            'username' => $username, 'password' => $password, 'database' => 'master',
            'ssl_mode' => 'require', 'connect_timeout' => 5,
        ]);
        $place = ['database' => $databases['db'], 'schema' => 'dbo'];
        $select = self::reader($scratch);
        $this->roundTrip($id, $place, $select, static fn (string $sql) => $scratch->exec($sql));

        // The SQL export (GO batches) restored into another database.
        $sql = $this->export($id, $place + ['format' => 'sql', 'source' => ['kind' => 'tables', 'tables' => ['src']], 'options' => ['content' => 'structure_and_data', 'dropTables' => false]]);
        $this->assertStringContainsString("\nGO\n", $sql);
        $this->import($id, 'src.sql', 'sql', $sql, ['database' => $databases['copy'], 'schema' => 'dbo', 'table' => null]);
        $this->assertSame($select('SELECT * FROM src ORDER BY id'), self::reader($open($databases['copy']))('SELECT * FROM src ORDER BY id'));

        $this->manyRows($id, $place, $select);
    }

    public function test_sqlite(): void
    {
        $files = [];

        foreach (['db', 'copy'] as $which) {
            $files[$which] = storage_path('app/sqlite/dbstudio_it_roundtrip_'.bin2hex(random_bytes(4)).'.sqlite');
        }

        $this->cleanup[] = static function () use ($files): void {
            gc_collect_cycles();

            foreach ($files as $file) {
                @unlink($file);
            }
        };
        $scratch = new PDO('sqlite:'.$files['db'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        (new PDO('sqlite:'.$files['copy']))->exec('CREATE TABLE placeholder (id INTEGER)');

        foreach (self::fixture('sqlite') as $sql) {
            $scratch->exec($sql);
        }

        $id = $this->createAndConnect(['name' => 'IT SQLite', 'type' => 'sqlite', 'file_path' => basename($files['db'])]);
        $copy = $this->createAndConnect(['name' => 'IT SQLite copy', 'type' => 'sqlite', 'file_path' => basename($files['copy'])]);
        $place = ['database' => 'main', 'schema' => null];
        $select = self::reader($scratch);
        $this->roundTrip($id, $place, $select, static fn (string $sql) => $scratch->exec($sql));

        $sql = $this->export($id, $place + ['format' => 'sql', 'source' => ['kind' => 'tables', 'tables' => ['src']], 'options' => ['content' => 'structure_and_data', 'dropTables' => false]]);
        $this->import($copy, 'src.sql', 'sql', $sql, ['database' => 'main', 'schema' => null, 'table' => null]);
        $this->assertSame($select('SELECT * FROM src ORDER BY id'), self::reader(new PDO('sqlite:'.$files['copy']))('SELECT * FROM src ORDER BY id'));

        $this->manyRows($id, $place, $select);

        // A file cannot reach other files on the server.
        $outside = storage_path('app/sqlite/dbstudio_it_attached_'.bin2hex(random_bytes(4)).'.sqlite');
        $this->cleanup[] = static fn () => @unlink($outside);
        $row = $this->import($id, 'attach.sql', 'sql', "CREATE TABLE before_attach (a INT);\nATTACH DATABASE '{$outside}' AS other;\nCREATE TABLE other.x (a INT);\n", $place + ['table' => null], [], 'failed');
        $this->assertSame([1, 'statement_failed'], [$row['statementsRun'], $row['error']['code']]);
        $this->assertStringContainsString('Statement 2 on line 2', $row['error']['message']);
        $this->assertFileDoesNotExist($outside);
    }
}
