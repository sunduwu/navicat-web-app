<?php

declare(strict_types=1);

namespace Tests\Integration\Backups;

use App\Data\Backup\BackupContext;
use App\Enums\Backup\BackupContent;
use App\Enums\DatabaseType;
use App\Exceptions\Backup\BackupFailedException;
use App\Services\Backup\Strategies\MySqlBackupStrategy;

/**
 * mysqldump / mysql against the MariaDB server configured as DB_IT_MARIADB_*.
 */
class MariaDbBackupTest extends BackupIntegrationTestCase
{
    protected function type(): DatabaseType
    {
        return DatabaseType::MariaDB;
    }

    protected function envPrefix(): string
    {
        return 'DB_IT_MARIADB';
    }

    protected function requiredTools(): array
    {
        return ['BACKUP_MYSQLDUMP', 'BACKUP_MYSQL'];
    }

    protected function dropDatabase(string $name): void
    {
        $this->driver(null)->executeQuery('DROP DATABASE IF EXISTS `'.str_replace('`', '``', $name).'`');
    }

    private function fixture(string $database): void
    {
        $driver = $this->driver($database);
        foreach ([
            'CREATE TABLE customers (id INT PRIMARY KEY, name VARCHAR(100) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE orders (id INT PRIMARY KEY AUTO_INCREMENT, customer_id INT NOT NULL, note TEXT NULL, payload BLOB NULL, CONSTRAINT fk_orders_customer FOREIGN KEY (customer_id) REFERENCES customers (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE `odd name` (`it\'s` INT NULL) ENGINE=InnoDB',
            "INSERT INTO customers VALUES (1, 'Ana'), (2, 'Bén ☕')",
            "INSERT INTO orders (customer_id, note, payload) VALUES (1, 'first', 0x00FF10), (2, NULL, NULL), (2, 'quote '' and \\\\ slash', 0x7f)",
            'INSERT INTO `odd name` VALUES (7)',
            'CREATE VIEW order_summary AS SELECT c.name, COUNT(*) AS orders FROM customers c JOIN orders o ON o.customer_id = c.id GROUP BY c.name',
            'CREATE PROCEDURE count_orders(OUT total INT) BEGIN SELECT COUNT(*) INTO total FROM orders; END',
            "CREATE TRIGGER orders_note BEFORE INSERT ON orders FOR EACH ROW SET NEW.note = COALESCE(NEW.note, 'none')",
        ] as $statement) {
            $driver->executeQuery($statement);
        }
    }

    public function test_a_whole_backup_restores_into_a_new_database(): void
    {
        $source = $this->newDatabase('src');
        $this->fixture($source);

        $file = $this->backUp($source, BackupContent::Both);
        $target = $this->newDatabase('new');
        $outcome = $this->restoreInto($file, $target, BackupContent::Both);

        $this->assertSame([], $outcome->warnings);
        $this->assertSame($this->objects($source), $this->objects($target));
        $this->assertContains('order_summary:view', $this->objects($target)['tables']);
        $this->assertSame(3, (int) $this->scalar($target, 'SELECT COUNT(*) FROM orders'));
        $this->assertSame('00ff10', (string) $this->scalar($target, 'SELECT LOWER(HEX(payload)) FROM orders WHERE id = 1'));
        $this->assertSame('Bén ☕', $this->scalar($target, 'SELECT name FROM customers WHERE id = 2'));
        $this->assertSame("quote ' and \\ slash", $this->scalar($target, 'SELECT note FROM orders WHERE id = 3'));
        $this->assertSame(7, (int) $this->scalar($target, 'SELECT `it\'s` FROM `odd name`'));
        // DEFINER was left out: the restored objects belong to the account that restored them.
        $this->assertSame(0, (int) $this->scalar($target, "SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND DEFINER NOT LIKE CONCAT(SUBSTRING_INDEX(CURRENT_USER(), '@', 1), '@%')"));
    }

    public function test_structure_only_and_data_only_backups_of_chosen_tables(): void
    {
        $source = $this->newDatabase('src');
        $this->fixture($source);

        $structure = $this->backUp($source, BackupContent::Structure, ['customers', 'odd name']);
        $target = $this->newDatabase('new');
        $this->restoreInto($structure, $target, BackupContent::Structure);
        $this->assertSame(['customers:table', 'odd name:table'], $this->objects($target)['tables']);
        $this->assertSame(0, (int) $this->scalar($target, 'SELECT COUNT(*) FROM customers'));

        $data = $this->backUp($source, BackupContent::Data, ['customers']);
        $this->strategy()->emptyTables($this->config($target), $target, [$this->reference('customers')]);
        $this->restoreInto($data, $target, BackupContent::Data, ['customers'], original: true);
        $this->assertSame(2, (int) $this->scalar($target, 'SELECT COUNT(*) FROM customers'));
        $this->assertSame([], $this->objects($target)['routines'], 'A backup of chosen tables has no routines.');
    }

    public function test_an_existing_database_name_is_refused(): void
    {
        $source = $this->newDatabase('src');
        $this->assertTrue($this->strategy()->databaseExists($this->config(), strtoupper($source)));

        $this->expectExceptionMessage('already exists');
        $this->strategy()->createDatabase($this->config(), $source);
    }

    public function test_the_tool_error_reaches_the_user_without_the_password(): void
    {
        $config = $this->config(null, 'wrong-'.bin2hex(random_bytes(4)));
        $strategy = $this->strategy();
        $this->assertInstanceOf(MySqlBackupStrategy::class, $strategy);

        try {
            $strategy->backup(new BackupContext($config, 'mysql', [], BackupContent::Structure, null), $this->work.'/denied.part', $this->progress());
            $this->fail('A wrong password reached a backup.');
        } catch (BackupFailedException $exception) {
            $this->assertSame('backup_failed', $exception->errorCode());
            $this->assertStringContainsString('Access denied', $exception->getMessage());
            $this->assertStringNotContainsString($config->password() ?? '', $exception->getMessage());
        }
    }
}
