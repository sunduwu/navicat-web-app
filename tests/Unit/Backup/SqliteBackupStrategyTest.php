<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Data\Backup\BackupContext;
use App\Data\Backup\RestoreContext;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupContent;
use App\Enums\DatabaseType;
use App\Exceptions\Backup\BackupFailedException;
use App\Services\Backup\BackupProgress;
use App\Services\Backup\BackupStrategyFactory;
use App\Services\Backup\Strategies\SqliteBackupStrategy;
use App\Services\Database\DatabaseConnectionManager;
use PDO;
use Tests\TestCase;

/**
 * Real SQLite files in storage/app/sqlite, all named dbstudio_it_*.
 */
class SqliteBackupStrategyTest extends TestCase
{
    private string $folder;

    private string $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = storage_path('app/sqlite');
        if (! is_dir($this->folder)) {
            mkdir($this->folder, 0777, true);
        }
        $this->source = $this->folder.DIRECTORY_SEPARATOR.'dbstudio_it_bk_'.bin2hex(random_bytes(3)).'.sqlite';
        $pdo = new PDO('sqlite:'.$this->source);
        foreach ([
            'CREATE TABLE customers (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
            'CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER NOT NULL REFERENCES customers (id), note TEXT, payload BLOB)',
            'CREATE INDEX orders_customer ON orders (customer_id)',
            "INSERT INTO customers VALUES (1, 'Ana'), (2, 'Bén ☕')",
            "INSERT INTO orders (customer_id, note, payload) VALUES (1, 'first', X'00FF10'), (2, NULL, NULL), (2, 'quote '' here', X'7F')",
            'CREATE VIEW order_summary AS SELECT c.name, COUNT(*) AS orders FROM customers c JOIN orders o ON o.customer_id = c.id GROUP BY c.name',
            "CREATE TRIGGER orders_note AFTER INSERT ON orders WHEN NEW.note IS NULL BEGIN UPDATE orders SET note = 'none' WHERE id = NEW.id; END",
        ] as $statement) {
            $pdo->exec($statement);
        }
        $pdo = null;
    }

    protected function tearDown(): void
    {
        $this->app->make(DatabaseConnectionManager::class)->disconnectAll();
        foreach (glob($this->folder.DIRECTORY_SEPARATOR.'dbstudio_it_bk_*') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob(storage_path('framework/testing/dbstudio_it_bk_*')) ?: [] as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function strategy(): SqliteBackupStrategy
    {
        $strategy = $this->app->make(BackupStrategyFactory::class)->for(DatabaseType::SQLite);
        $this->assertInstanceOf(SqliteBackupStrategy::class, $strategy);

        return $strategy;
    }

    private function config(?string $file = null): ConnectionConfig
    {
        return new ConnectionConfig(id: 'profile:sqlite-it', type: DatabaseType::SQLite, filePath: $file ?? $this->source);
    }

    private function progress(): BackupProgress
    {
        return new BackupProgress(static function (): void {}, static fn (): bool => false);
    }

    /**
     * @param  list<string>  $tables
     */
    private function backUp(BackupContent $content, array $tables, string $extension): string
    {
        $part = storage_path('framework/testing/dbstudio_it_bk_'.bin2hex(random_bytes(3)).'.'.$extension.'.part');
        if (! is_dir(dirname($part))) {
            mkdir(dirname($part), 0777, true);
        }
        $this->strategy()->backup(new BackupContext($this->config(), 'main', array_map(static fn (string $name): TableReference => new TableReference($name), $tables), $content, '3.45'), $part, $this->progress());
        $file = substr($part, 0, -5);
        rename($part, $file);

        return $file;
    }

    /**
     * @return array{objects: list<string>, rows: array<string, int>}
     */
    private function describe(string $file): array
    {
        $pdo = new PDO('sqlite:'.$file, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $column = static fn (string $sql): array => array_map('strval', ($pdo->query($sql) ?: throw new \RuntimeException($sql))->fetchAll(PDO::FETCH_COLUMN));
        $objects = array_values($column("SELECT type || ':' || name FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY type, name"));
        $rows = [];
        foreach ($column("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'") as $table) {
            $rows[$table] = (int) ($column('SELECT COUNT(*) FROM "'.$table.'"')[0] ?? 0);
        }

        return ['objects' => $objects, 'rows' => $rows];
    }

    public function test_whole_backup_and_restore_into_a_new_file_keeps_everything(): void
    {
        $file = $this->backUp(BackupContent::Both, [], 'sqlite.gz');
        $this->assertStringStartsWith('SQLite format 3', (string) gzdecode((string) file_get_contents($file)));

        $name = 'dbstudio_it_bk_new_'.bin2hex(random_bytes(3));
        $this->assertFalse($this->strategy()->databaseExists($this->config(), $name));
        $this->strategy()->createDatabase($this->config(), $name);
        $this->assertTrue($this->strategy()->databaseExists($this->config(), $name));
        $this->strategy()->restore(new RestoreContext($this->config(), $name, BackupContent::Both, [], true, DatabaseType::SQLite), $file, $this->progress());

        $target = $this->folder.DIRECTORY_SEPARATOR.$name.'.sqlite';
        $this->assertSame($this->describe($this->source), $this->describe($target));
        $payload = (new PDO('sqlite:'.$target, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]))->query('SELECT lower(hex(payload)) FROM orders WHERE id = 1');
        $this->assertNotFalse($payload);
        $this->assertSame('00ff10', $payload->fetchColumn());
    }

    public function test_a_script_of_chosen_tables_restores_with_their_triggers(): void
    {
        $file = $this->backUp(BackupContent::Both, ['customers', 'orders'], 'sql.gz');
        $name = 'dbstudio_it_bk_new_'.bin2hex(random_bytes(3));
        $this->strategy()->createDatabase($this->config(), $name);
        $this->strategy()->restore(new RestoreContext($this->config(), $name, BackupContent::Both, [new TableReference('customers'), new TableReference('orders')], true, DatabaseType::SQLite), $file, $this->progress());

        $restored = $this->describe($this->folder.DIRECTORY_SEPARATOR.$name.'.sqlite');
        $this->assertSame(['index:orders_customer', 'table:customers', 'table:orders', 'trigger:orders_note'], $restored['objects']);
        $this->assertSame(['customers' => 2, 'orders' => 3], $restored['rows']);
    }

    public function test_structure_only_script_has_no_rows(): void
    {
        $file = $this->backUp(BackupContent::Structure, [], 'sql.gz');
        $script = (string) gzdecode((string) file_get_contents($file));

        $this->assertStringContainsString('CREATE TABLE', $script);
        $this->assertStringContainsString('CREATE VIEW', $script);
        $this->assertStringContainsString('CREATE TRIGGER', $script);
        $this->assertStringNotContainsString('INSERT INTO', $script);
    }

    public function test_original_restore_replaces_the_file(): void
    {
        $file = $this->backUp(BackupContent::Both, [], 'sqlite.gz');
        (new PDO('sqlite:'.$this->source))->exec('DELETE FROM orders');
        $this->app->make(DatabaseConnectionManager::class)->connection($this->config());

        $this->strategy()->restore(new RestoreContext($this->config(), 'main', BackupContent::Both, [], true, DatabaseType::SQLite, original: true), $file, $this->progress());

        $this->assertSame(3, $this->describe($this->source)['rows']['orders']);
        $this->assertSame([], glob($this->folder.DIRECTORY_SEPARATOR.'*.restore-*') ?: []);
    }

    public function test_restore_names_must_stay_inside_the_allowed_folder(): void
    {
        foreach (['../x', 'a/b', 'a\\b', '', '.hidden', basename($this->source, '.sqlite')] as $name) {
            try {
                $this->strategy()->createDatabase($this->config(), $name);
                $this->fail("Accepted {$name}");
            } catch (BackupFailedException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertFileDoesNotExist(dirname($this->folder).DIRECTORY_SEPARATOR.'x.sqlite');
    }

    public function test_a_damaged_file_is_refused_and_the_original_is_kept(): void
    {
        $bad = storage_path('framework/testing/dbstudio_it_bk_bad.sqlite.gz');
        file_put_contents($bad, (string) gzencode('not a database'));

        try {
            $this->strategy()->restore(new RestoreContext($this->config(), 'main', BackupContent::Both, [], true, DatabaseType::SQLite, original: true), $bad, $this->progress());
            $this->fail('A damaged file replaced the database.');
        } catch (BackupFailedException $exception) {
            $this->assertSame('This backup file is damaged or missing.', $exception->getMessage());
        }
        $this->assertSame(3, $this->describe($this->source)['rows']['orders']);
    }
}
