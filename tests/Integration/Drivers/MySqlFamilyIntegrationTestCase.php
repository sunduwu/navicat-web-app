<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Contracts\Database\ObjectEditorInterface;
use App\Contracts\Database\RecordEditorInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Records\RowChange;
use App\Drivers\MySQL\MySqlObjectPlanner;
use App\Enums\DatabaseObjectType;
use App\Exceptions\Database\QueryExecutionException;
use App\Support\Sql\CreateStatementParser;
use PDO;

/**
 * Shared fixture for MySQL-protocol engines. The scratch database is always named
 * dbstudio_it_* and is the only thing created or dropped on the server.
 */
abstract class MySqlFamilyIntegrationTestCase extends NetworkDriverIntegrationTestCase
{
    use ObjectEditingIntegration;
    use RoutineRunIntegration;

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

    protected function objectFixtures(): array
    {
        $this->driver->executeQuery("CREATE PROCEDURE dbs_proc(IN p_id INT)\nBEGIN\n  SELECT name FROM dbs_customers WHERE id = p_id;\nEND");
        $this->driver->executeQuery('CREATE FUNCTION dbs_fn(a INT) RETURNS INT DETERMINISTIC RETURN a + 1');
        $this->driver->executeQuery("CREATE TRIGGER dbs_trg BEFORE INSERT ON dbs_customers FOR EACH ROW SET NEW.note = 'from trigger'");

        return [
            $this->objectRef(DatabaseObjectType::View, 'dbs_big_customers'),
            $this->objectRef(DatabaseObjectType::Procedure, 'dbs_proc', lookupName: 'dbs_proc'),
            $this->objectRef(DatabaseObjectType::Function, 'dbs_fn', lookupName: 'dbs_fn'),
            $this->objectRef(DatabaseObjectType::Trigger, 'dbs_trg', 'dbs_customers'),
        ];
    }

    protected function routineFixtures(): array
    {
        $this->driver->executeQuery('CREATE FUNCTION dbs_add(a INT, b INT) RETURNS INT DETERMINISTIC RETURN a + b');
        $this->driver->executeQuery('CREATE FUNCTION dbs_echo(s VARCHAR(200)) RETURNS VARCHAR(200) DETERMINISTIC RETURN s');
        $this->driver->executeQuery("CREATE PROCEDURE dbs_report(IN p_min INT, OUT p_count INT, INOUT p_tag VARCHAR(20))
            BEGIN
              SELECT id, name FROM dbs_customers WHERE id >= p_min ORDER BY id;
              SELECT COUNT(*) AS total FROM dbs_customers;
              SELECT COUNT(*) INTO p_count FROM dbs_customers WHERE id >= p_min;
              SET p_tag = CONCAT(p_tag, '!');
            END");

        return [
            'add' => $this->objectRef(DatabaseObjectType::Function, 'dbs_add', lookupName: 'dbs_add'),
            'echo' => $this->objectRef(DatabaseObjectType::Function, 'dbs_echo', lookupName: 'dbs_echo'),
            'report' => $this->objectRef(DatabaseObjectType::Procedure, 'dbs_report', lookupName: 'dbs_report'),
        ];
    }

    private function insertedNote(): ?string
    {
        $this->driver->executeQuery("INSERT INTO dbs_customers (name, email) VALUES ('Trig', 'trig@example.test')");
        $note = $this->driver->executeQuery("SELECT note FROM dbs_customers WHERE email = 'trig@example.test'")->rows[0][0] ?? null;

        return is_string($note) ? $note : null;
    }

    public function test_failed_trigger_save_restores_the_original(): void
    {
        $this->driver->executeQuery("CREATE TRIGGER dbs_trg BEFORE INSERT ON dbs_customers FOR EACH ROW SET NEW.note = 'from trigger'");
        $trigger = $this->objectRef(DatabaseObjectType::Trigger, 'dbs_trg', 'dbs_customers');

        // No temporary copy for triggers: the DROP runs, then the engine refuses the body.
        $result = $this->saveObject($trigger, 'CREATE TRIGGER dbs_trg BEFORE INSERT ON dbs_customers FOR EACH ROW SET NEW.nope = 1');

        $this->assertFalse($result->succeeded);
        $this->assertSame(1, $result->failedIndex);
        $this->assertTrue($result->restored);
        $this->assertNotNull($this->objectEditor()->readObjectDefinition($trigger));
        $this->assertSame('from trigger', $this->insertedNote());
    }

    public function test_view_with_bad_select_fails_before_the_drop(): void
    {
        $view = $this->objectRef(DatabaseObjectType::View, 'dbs_big_customers');
        $before = $this->objectEditor()->readObjectDefinition($view);

        $result = $this->saveObject($view, 'CREATE VIEW dbs_big_customers AS SELECT nope FROM dbs_customers');

        $this->assertFalse($result->succeeded);
        $this->assertSame(0, $result->failedIndex);
        $this->assertSame([], $result->applied);
        $this->assertNull($result->restored);
        $this->assertSame($before, $this->objectEditor()->readObjectDefinition($view));
        $this->assertSame(0, $this->firstInt($this->driver->executeQuery(
            "SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = ? AND TABLE_NAME LIKE '\\_\\_dbstudio\\_tmp\\_%'",
            [$this->fixtureDatabase()],
        )));
    }

    public function test_trigger_with_another_definer_is_allowed_for_a_privileged_account(): void
    {
        $currentUser = $this->driver->executeQuery('SELECT CURRENT_USER()')->rows[0][0] ?? '';
        $grants = array_map(static fn (array $row): string => is_string($row[0]) ? $row[0] : '', $this->driver->executeQuery('SHOW GRANTS')->rows);

        if (! MySqlObjectPlanner::definerAllowed('`dbs_nobody`@`localhost`', is_string($currentUser) ? $currentUser : '', $grants)) {
            $this->markTestSkipped('The test account cannot name another definer.');
        }

        $result = $this->saveObject(null, 'CREATE DEFINER=`dbs_nobody`@`localhost` TRIGGER dbs_trg2 BEFORE UPDATE ON dbs_customers FOR EACH ROW SET NEW.note = NEW.note');

        $this->assertTrue($result->succeeded, (string) $result->message);
    }

    public function test_unqualified_statement_runs_in_the_object_database(): void
    {
        $driver = $this->makeDriver();
        $driver->connect($this->serverConfig(null));

        try {
            $this->assertInstanceOf(ObjectEditorInterface::class, $driver);
            $driver->executeQuery('USE information_schema');
            $view = $this->objectRef(DatabaseObjectType::View, 'dbs_big_customers');
            $head = CreateStatementParser::for($driver->type())->parse('CREATE VIEW dbs_big_customers AS SELECT id FROM dbs_customers');
            $target = new ObjectReference($this->fixtureDatabase(), null, $head->kind, $head->name);
            $plan = $driver->planObjectSave($view, $driver->readObjectDefinition($view), $target, $head);

            $result = $driver->applyObjectPlan($plan, $target, new QueryOptions(timeoutSeconds: 30));

            $this->assertTrue($result->succeeded, (string) $result->message);
            $this->assertSame('information_schema', $driver->executeQuery('SELECT DATABASE()')->rows[0][0] ?? null);
            $this->assertSame(1, $this->firstInt($this->driver->executeQuery(
                "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'dbs_big_customers'",
                [$this->fixtureDatabase()],
            )));
        } finally {
            $driver->disconnect();
        }
    }

    public function test_objects_keep_the_sql_mode_they_were_created_with(): void
    {
        $this->driver->executeQuery("SET SESSION sql_mode = 'PIPES_AS_CONCAT'");
        $this->driver->executeQuery("CREATE TRIGGER dbs_trg BEFORE INSERT ON dbs_customers FOR EACH ROW SET NEW.note = 'from ' || 'trigger'");
        $this->driver->executeQuery("CREATE FUNCTION dbs_join() RETURNS VARCHAR(20) DETERMINISTIC RETURN 'a' || 'b'");
        $this->driver->executeQuery("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
        $trigger = $this->objectRef(DatabaseObjectType::Trigger, 'dbs_trg', 'dbs_customers');
        $function = $this->objectRef(DatabaseObjectType::Function, 'dbs_join', lookupName: 'dbs_join');

        $this->assertTrue($this->saveObject($trigger, (string) $this->objectEditor()->readObjectDefinition($trigger))->succeeded);
        $this->assertTrue($this->saveObject($function, (string) $this->objectEditor()->readObjectDefinition($function))->succeeded);
        // Also when the save fails and the original is restored.
        $this->assertTrue($this->saveObject($trigger, 'CREATE TRIGGER dbs_trg BEFORE INSERT ON dbs_customers FOR EACH ROW SET NEW.nope = 1')->restored);

        $this->assertSame('STRICT_TRANS_TABLES', $this->driver->executeQuery('SELECT @@SESSION.sql_mode')->rows[0][0] ?? null);
        $this->assertSame('from trigger', $this->insertedNote());
        $this->assertSame('ab', $this->driver->executeQuery('SELECT dbs_join()')->rows[0][0] ?? null);
    }

    public function test_connection_lost_after_the_drop_restores_the_original(): void
    {
        $this->driver->executeQuery("CREATE TRIGGER dbs_trg BEFORE INSERT ON dbs_customers FOR EACH ROW SET NEW.note = 'from trigger'");
        $trigger = $this->objectRef(DatabaseObjectType::Trigger, 'dbs_trg', 'dbs_customers');
        [$plan, $target, $options] = $this->planObject($trigger, 'CREATE TRIGGER dbs_trg BEFORE INSERT ON dbs_customers FOR EACH ROW SET NEW.note = NEW.note');
        $this->assertSame(0, $plan->dropIndex);
        $killed = new ObjectSavePlan([$plan->statements[0], 'KILL CONNECTION_ID()', $plan->statements[1]], $plan->warnings, false, $plan->path, $plan->restore, 0);

        $result = $this->objectEditor()->applyObjectPlan($killed, $target, $options);

        $this->assertFalse($result->succeeded);
        $this->assertTrue($result->restored, (string) $result->message);
        $this->assertSame('from trigger', $this->insertedNote());
    }

    public function test_object_whose_definer_cannot_be_restored_is_not_dropped(): void
    {
        $head = CreateStatementParser::for($this->driver->type())->parse('CREATE DEFINER=CURRENT_USER TRIGGER dbs_trg BEFORE INSERT ON dbs_customers FOR EACH ROW SET NEW.note = 1');
        $original = 'CREATE DEFINER=`admin`@`%` TRIGGER dbs_trg BEFORE INSERT ON dbs_customers FOR EACH ROW SET NEW.note = 2';

        $this->assertNull(MySqlObjectPlanner::unrestorableDefiner($original, $this->driver->type(), static fn (?string $definer): bool => true));
        $this->assertSame('`admin`@`%`', MySqlObjectPlanner::unrestorableDefiner($original, $this->driver->type(), static fn (?string $definer): bool => $definer === null || $definer === $head->definer));
    }

    public function test_comments_with_placeholder_characters_round_trip(): void
    {
        $this->driver->executeQuery("CREATE PROCEDURE dbs_odd()\nBEGIN\n  -- what? :name\n  # don't ask? :x\n  /* a ? b :c */\n  SELECT 'q?' AS a;\nEND");
        $procedure = $this->objectRef(DatabaseObjectType::Procedure, 'dbs_odd', lookupName: 'dbs_odd');
        $before = $this->objectEditor()->readObjectDefinition($procedure);
        $this->assertStringContainsString("# don't ask? :x", (string) $before);

        $result = $this->saveObject($procedure, (string) $before);

        $this->assertTrue($result->succeeded, (string) $result->message);
        $this->assertSame($before, $this->objectEditor()->readObjectDefinition($procedure));
    }
}
