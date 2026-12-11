<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Contracts\Database\RecordEditorInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Records\RowChange;
use App\Exceptions\Database\QueryExecutionException;
use PDO;

/**
 * Shared fixture for MySQL-protocol engines. The scratch database is always named
 * dbstudio_it_* and is the only thing created or dropped on the server.
 */
abstract class MySqlFamilyIntegrationTestCase extends NetworkDriverIntegrationTestCase
{
    private ?string $database = null;

    protected function requiredExtension(): string
    {
        return 'pdo_mysql';
    }

    protected function config(array $overrides = []): ConnectionConfig
    {
        return $this->serverConfig($this->fixtureDatabase(), $overrides);
    }

    protected function fixtureDatabase(): string
    {
        return $this->database ??= 'dbstudio_it_'.strtolower(class_basename(static::class)).'_'.bin2hex(random_bytes(3));
    }

    protected function readWriteTransactionStatement(): string
    {
        return 'START TRANSACTION READ WRITE';
    }

    protected function transactionalDdl(): bool
    {
        return false;
    }

    protected function integerType(): string
    {
        return 'int';
    }

    protected function slowStatement(): string
    {
        // A real workload. SLEEP() is not used: MariaDB 10.1 interrupts it at the limit
        // but reports that by returning 1 instead of raising error 1969.
        return 'SELECT COUNT(*) FROM information_schema.COLLATIONS a, information_schema.COLLATIONS b,
                information_schema.COLLATIONS c, information_schema.COLLATIONS d';
    }

    protected function createFixture(): void
    {
        $admin = $this->admin();
        $name = $this->fixtureDatabase();
        $admin->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4");
        $admin->exec("USE `{$name}`");

        $admin->exec('CREATE TABLE dbs_customers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            email VARCHAR(190) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            note VARCHAR(255) NULL,
            UNIQUE KEY dbs_customers_email_unique (email)
        ) ENGINE=InnoDB');

        $admin->exec('CREATE TABLE dbs_orders (
            id INT AUTO_INCREMENT PRIMARY KEY,
            customer_id INT NOT NULL,
            total DECIMAL(10,2) NOT NULL,
            payload VARBINARY(16) NULL,
            KEY dbs_orders_total_idx (total),
            CONSTRAINT dbs_orders_customer_fk FOREIGN KEY (customer_id) REFERENCES dbs_customers (id) ON DELETE CASCADE
        ) ENGINE=InnoDB');

        $admin->exec('CREATE VIEW dbs_big_customers AS SELECT id, name FROM dbs_customers WHERE id > 1');
        $admin->exec("INSERT INTO dbs_customers (name, email) VALUES ('Ada', 'ada@example.test'), ('Grace', 'grace@example.test'), ('Edsger', 'edsger@example.test')");
        $admin->exec("INSERT INTO dbs_orders (customer_id, total, payload) VALUES (1, 10.50, UNHEX('DEADBEEF'))");
    }

    protected function dropFixture(): void
    {
        if ($this->database === null) {
            return;
        }

        $name = $this->database;

        // Guard: never drop anything outside the agreed scratch prefix.
        if (! str_starts_with($name, 'dbstudio_it_')) {
            return;
        }

        $this->admin()->exec("DROP DATABASE IF EXISTS `{$name}`");
    }

    private function admin(): PDO
    {
        $config = $this->serverConfig(null);

        return new PDO(
            sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $config->host, $config->effectivePort()),
            $config->username,
            $config->password(),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5],
        );
    }

    public function test_metadata_without_a_selected_database_lists_databases(): void
    {
        $driver = $this->makeDriver();
        $driver->connect($this->serverConfig(null));

        try {
            $databases = $driver->getDatabases();
            $names = array_map(static fn ($db): string => $db->name, $databases);

            $this->assertContains($this->fixtureDatabase(), $names);
            $system = array_values(array_filter($databases, static fn ($db): bool => $db->name === 'information_schema'));
            $this->assertTrue($system === [] || $system[0]->isSystem);

            // Tables of another database can be inspected by name.
            $this->assertNotEmpty($driver->getTables($this->fixtureDatabase()));
        } finally {
            $driver->disconnect();
        }
    }

    public function test_multiple_statements_in_one_call_are_rejected(): void
    {
        $this->expectException(QueryExecutionException::class);

        $this->driver->executeQuery('SELECT 1; DROP TABLE dbs_orders');
    }

    public function test_session_timeout_setting_is_restored_after_a_statement(): void
    {
        $this->driver->executeQuery('SELECT 1', [], new QueryOptions(timeoutSeconds: 1));

        // A statement after a short-timeout statement is not cut short by it.
        $result = $this->driver->executeQuery('SELECT SLEEP(1.2)', [], new QueryOptions(timeoutSeconds: 5));
        $this->assertSame(0, $this->firstInt($result));
    }

    public function test_row_edits_run_in_strict_mode_and_restore_the_session_mode(): void
    {
        $this->assertInstanceOf(RecordEditorInterface::class, $this->driver);
        $this->driver->executeQuery("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");

        $this->driver->beginTransaction();

        try {
            $statement = $this->driver->rowChangeStatement($this->table('dbs_customers'), RowChange::update(['id' => 1], ['name' => null]));
            $this->driver->executeQuery($statement->sql, $statement->bindings);
            $this->fail('NULL in a NOT NULL column must fail, not become an empty string.');
        } catch (QueryExecutionException $exception) {
            $this->assertSame('23000', $exception->sqlState);
        } finally {
            $this->driver->rollBackTransaction();
        }

        $this->assertSame([['NO_ENGINE_SUBSTITUTION']], $this->driver->executeQuery('SELECT @@SESSION.sql_mode')->rows);
        $this->assertSame([['Ada']], $this->driver->executeQuery('SELECT name FROM dbs_customers WHERE id = 1')->rows);

        $this->driver->beginTransaction();
        $this->driver->commitTransaction();
        $this->assertSame([['NO_ENGINE_SUBSTITUTION']], $this->driver->executeQuery('SELECT @@SESSION.sql_mode')->rows);
    }

    public function test_on_update_and_collation_survive_a_column_rename(): void
    {
        $this->driver->executeQuery('CREATE TABLE dbs_stamped (
            id INT AUTO_INCREMENT PRIMARY KEY,
            label VARCHAR(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT \'x\' COMMENT \'the label\',
            changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB COMMENT=\'stamped rows\'');

        $before = $this->definition('dbs_stamped');
        $this->assertSame('utf8mb4_bin', $before->column('label')?->collation);
        $this->assertNotNull($before->column('changed_at')?->onUpdate);
        $this->assertSame('stamped rows', $before->options->comment);
        $this->assertSame('InnoDB', $before->options->engine);

        $this->changeTable('dbs_stamped', function (array $d): array {
            $d['columns'][1]['name'] = 'title';
            $d['columns'][2]['name'] = 'touched_at';

            return $d;
        });

        $after = $this->definition('dbs_stamped');
        $title = $after->column('title');
        $touched = $after->column('touched_at');
        $changed = $before->column('changed_at'); // non-null: checked above
        $this->assertNotNull($title);
        $this->assertNotNull($touched);
        $this->assertSame('utf8mb4_bin', $title->collation);
        $this->assertSame('the label', $title->comment);
        $this->assertSame('x', $title->default->value);
        $this->assertSame(strtolower((string) $changed->onUpdate), strtolower((string) $touched->onUpdate));
        $this->assertSame($changed->default->toArray(), $touched->default->toArray());
        $this->assertSame('stamped rows', $after->options->comment);
    }
}
