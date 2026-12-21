<?php

declare(strict_types=1);

namespace Tests\Integration\Backups;

use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupContent;
use App\Enums\DatabaseType;
use App\Services\Database\DatabaseConnectionManager;

/**
 * The built-in CockroachDB backup against the throwaway node configured as
 * DB_IT_COCKROACH_*; skipped when that node is not running.
 */
class CockroachDbBackupTest extends BackupIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $host = (string) $this->env('DB_IT_COCKROACH_HOST');
        $port = (int) ($this->env('DB_IT_COCKROACH_PORT') ?: 26257);
        $socket = $host === '' ? false : @fsockopen($host, $port, $code, $message, 2);
        if ($socket === false) {
            $this->markTestSkipped('The CockroachDB test node (DB_IT_COCKROACH_*) is not reachable.');
        }
        fclose($socket);
    }

    protected function type(): DatabaseType
    {
        return DatabaseType::CockroachDB;
    }

    protected function envPrefix(): string
    {
        return 'DB_IT_COCKROACH';
    }

    protected function requiredTools(): array
    {
        return [];
    }

    protected function dropDatabase(string $name): void
    {
        $this->app->make(DatabaseConnectionManager::class)->disconnectAll();
        $this->driver(null)->executeQuery('DROP DATABASE IF EXISTS "'.str_replace('"', '""', $name).'" CASCADE');
    }

    protected function reference(string $name): TableReference
    {
        return new TableReference($name, 'public');
    }

    public function test_a_whole_backup_restores_into_a_new_database(): void
    {
        $source = $this->newDatabase('src');
        $driver = $this->driver($source);
        foreach ([
            'CREATE TABLE customers (id INT8 PRIMARY KEY, name STRING NOT NULL)',
            'CREATE TABLE orders (id INT8 PRIMARY KEY, customer_id INT8 NOT NULL REFERENCES customers (id), note STRING, payload BYTES)',
            "INSERT INTO customers VALUES (1, 'Ana'), (2, 'Bén ☕')",
            "INSERT INTO orders VALUES (1, 1, 'first', b'\\x00\\xff'), (2, 2, NULL, NULL)",
            'CREATE VIEW order_summary AS SELECT c.name, count(*) AS orders FROM customers c JOIN orders o ON o.customer_id = c.id GROUP BY c.name',
        ] as $statement) {
            $driver->executeQuery($statement);
        }

        $file = $this->backUp($source, BackupContent::Both);
        $target = $this->newDatabase('new');
        $this->restoreInto($file, $target, BackupContent::Both);

        $this->assertSame($this->objects($source, 'public')['tables'], $this->objects($target, 'public')['tables']);
        $this->assertSame(2, (int) $this->scalar($target, 'SELECT count(*) FROM orders'));
        $this->assertSame('Bén ☕', $this->scalar($target, 'SELECT name FROM customers WHERE id = 2'));
    }
}
