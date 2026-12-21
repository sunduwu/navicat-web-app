<?php

declare(strict_types=1);

namespace Tests\Integration\Backups;

use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupContent;
use App\Enums\DatabaseType;
use App\Services\Database\DatabaseConnectionManager;

/**
 * pg_dump / pg_restore against the PostgreSQL server configured as DB_IT_PGSQL_*.
 */
class PostgreSqlBackupTest extends BackupIntegrationTestCase
{
    protected function type(): DatabaseType
    {
        return DatabaseType::PostgreSQL;
    }

    protected function envPrefix(): string
    {
        return 'DB_IT_PGSQL';
    }

    protected function requiredTools(): array
    {
        return ['BACKUP_PG_DUMP', 'BACKUP_PG_RESTORE'];
    }

    protected function dropDatabase(string $name): void
    {
        $this->app->make(DatabaseConnectionManager::class)->disconnectAll();
        $this->driver(null)->executeQuery('DROP DATABASE IF EXISTS "'.str_replace('"', '""', $name).'" WITH (FORCE)');
    }

    protected function reference(string $name): TableReference
    {
        return new TableReference($name, 'public');
    }

    private function fixture(string $database): void
    {
        $driver = $this->driver($database);
        foreach ([
            'CREATE SEQUENCE invoice_no START 100',
            'CREATE TABLE customers (id integer PRIMARY KEY, name text NOT NULL)',
            "CREATE TABLE orders (id serial PRIMARY KEY, customer_id integer NOT NULL REFERENCES customers (id), note text, payload bytea, invoice integer DEFAULT nextval('invoice_no'))",
            'CREATE TABLE "odd name*" ("it\'s" integer)',
            "INSERT INTO customers VALUES (1, 'Ana'), (2, 'Bén ☕')",
            "INSERT INTO orders (customer_id, note, payload) VALUES (1, 'first', '\\x00ff10'), (2, NULL, NULL), (2, 'quote '' and \\ slash', '\\x7f')",
            'INSERT INTO "odd name*" VALUES (7)',
            'CREATE VIEW order_summary AS SELECT c.name, count(*) AS orders FROM customers c JOIN orders o ON o.customer_id = c.id GROUP BY c.name',
            'CREATE FUNCTION order_count() RETURNS bigint LANGUAGE sql AS $$ SELECT count(*) FROM orders $$',
            "CREATE FUNCTION note_default() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN NEW.note := coalesce(NEW.note, 'none'); RETURN NEW; END \$\$",
            'CREATE TRIGGER orders_note BEFORE INSERT ON orders FOR EACH ROW EXECUTE FUNCTION note_default()',
        ] as $statement) {
            $driver->executeQuery($statement);
        }
    }

    public function test_a_whole_backup_restores_into_a_new_database(): void
    {
        $source = $this->newDatabase('src');
        $this->fixture($source);

        $file = $this->backUp($source, BackupContent::Both);
        $this->assertStringStartsWith('PGDMP', (string) file_get_contents($file, false, null, 0, 5));
        $target = $this->newDatabase('new');
        $outcome = $this->restoreInto($file, $target, BackupContent::Both);

        $this->assertSame([], $outcome->warnings);
        $this->assertSame($this->objects($source, 'public'), $this->objects($target, 'public'));
        $this->assertSame(3, (int) $this->scalar($target, 'SELECT count(*) FROM orders'));
        $this->assertSame('00ff10', $this->scalar($target, "SELECT encode(payload, 'hex') FROM orders WHERE id = 1"));
        $this->assertSame('Bén ☕', $this->scalar($target, 'SELECT name FROM customers WHERE id = 2'));
        $this->assertSame("quote ' and \\ slash", $this->scalar($target, 'SELECT note FROM orders WHERE id = 3'));
        $this->assertSame(7, (int) $this->scalar($target, 'SELECT "it\'s" FROM "odd name*"'));
        $this->assertSame(3, (int) $this->scalar($target, 'SELECT order_count()'));
        $this->assertSame(102, (int) $this->scalar($target, 'SELECT last_value FROM invoice_no'));
    }

    public function test_structure_and_data_of_chosen_tables(): void
    {
        $source = $this->newDatabase('src');
        $this->fixture($source);

        // The pattern characters in "odd name*" match only that table.
        $structure = $this->backUp($source, BackupContent::Structure, ['customers', 'odd name*']);
        $target = $this->newDatabase('new');
        $this->restoreInto($structure, $target, BackupContent::Structure);
        $tables = $this->objects($target, 'public')['tables'];
        $this->assertSame(['customers:table', 'odd name*:table'], $tables);
        $this->assertSame(0, (int) $this->scalar($target, 'SELECT count(*) FROM customers'));

        $data = $this->backUp($source, BackupContent::Data, ['customers']);
        $this->strategy()->emptyTables($this->config($target), $target, [$this->reference('customers')]);
        $this->restoreInto($data, $target, BackupContent::Data, ['customers'], original: true);
        $this->assertSame(2, (int) $this->scalar($target, 'SELECT count(*) FROM customers'));
    }

    public function test_restoring_over_the_original_replaces_its_objects(): void
    {
        $source = $this->newDatabase('src');
        $this->fixture($source);
        $file = $this->backUp($source, BackupContent::Both);

        $this->driver($source)->executeQuery('DELETE FROM orders WHERE id = 3');
        $this->driver($source)->executeQuery('CREATE TABLE created_later (id integer)');
        $this->restoreInto($file, $source, BackupContent::Both, keepOwners: true, original: true);

        $this->assertSame(3, (int) $this->scalar($source, 'SELECT count(*) FROM orders'));
        // Objects made after the backup are left as they are.
        $this->assertContains('created_later:table', $this->objects($source, 'public')['tables']);
    }
}
