<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\ObjectEditorInterface;
use App\Contracts\Database\RecordEditorInterface;
use App\Contracts\Database\RowExportInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Query\FilterCondition;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\RowFilter;
use App\Data\Database\Query\SortClause;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Database\Records\RowChange;
use App\Drivers\MySQL\MySqlObjectPlanner;
use App\Enums\DatabaseObjectType;
use App\Enums\FilterOperator;
use App\Enums\SortDirection;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Export\ExportFailedException;
use App\Services\Export\SqlScript;
use App\Services\Export\Writers\SqlWriter;
use App\Support\Sql\CreateStatementParser;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Shared fixture for MySQL-protocol engines. The scratch database is always named
 * dbstudio_it_* and is the only thing created or dropped on the server.
 */
abstract class MySqlFamilyIntegrationTestCase extends NetworkDriverIntegrationTestCase
{
    use ObjectEditingIntegration;
    use RoutineRunIntegration;
    use RowExportIntegration;
    use RowImportIntegration;
    use ServerMonitorIntegration;
    use SqlExportIntegration;

    private ?string $database = null;

    protected function unknownSessionId(): string
    {
        return '4294967000';
    }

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
        $this->admin()->exec("DROP DATABASE IF EXISTS `{$name}_r`");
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

    public function test_query_export_cannot_write_through_a_procedure(): void
    {
        $this->driver->executeQuery('CREATE PROCEDURE dbs_sneak() BEGIN DELETE FROM dbs_orders; SELECT 1; END');
        $this->assertExportRefused('CALL dbs_sneak()');
        $this->driver->executeQuery('CREATE PROCEDURE dbs_sneak_late() BEGIN SELECT 1; COMMIT; DELETE FROM dbs_orders; END');
        $this->assertExportRefused('CALL dbs_sneak_late()');
    }

    public function test_query_export_refuses_several_results(): void
    {
        $this->driver->executeQuery('CREATE PROCEDURE dbs_two() BEGIN SELECT 1 AS a; SELECT 2 AS b; END');
        $exporter = $this->exporter();
        $exporter->beginExport(30);

        try {
            $this->rowsOf($exporter->streamQuery('CALL dbs_two()'));
            $this->fail('Expected the second result to be reported.');
        } catch (ExportFailedException $exception) {
            $this->assertSame('several_results', $exception->errorCode);
        } finally {
            $exporter->endExport();
        }
    }

    /**
     * An error in the middle of an unbuffered result must not look like its end.
     */
    public function test_export_fails_when_the_statement_is_interrupted_half_way(): void
    {
        $this->createNumbers(60000);
        $killer = $this->makeDriver();
        $killer->connect($this->config());
        $exporter = $this->exporter();
        $session = (string) $this->driver->sessionId();
        $exporter->beginExport(30);
        $seen = 0;

        try {
            foreach ($exporter->streamQuery('SELECT a.label, b.n FROM dbs_numbers a CROSS JOIN dbs_numbers b')->rows as $row) {
                if (++$seen === 1) {
                    $this->assertTrue($killer->cancelSession($session));
                }
            }

            $this->fail('Expected the interrupted result to fail.');
        } catch (DatabaseDriverException) {
            $this->assertLessThan(1000000, $seen);
        } finally {
            $exporter->endExport();
            $killer->disconnect();
        }
    }

    public function test_export_abandoned_half_way_does_not_read_the_rest(): void
    {
        $this->createNumbers(60000);
        $exporter = $this->exporter();
        $exporter->beginExport(30);

        foreach ($exporter->streamQuery('SELECT a.label FROM dbs_numbers a CROSS JOIN dbs_numbers b')->rows as $row) {
            break;
        }

        $started = microtime(true);
        $exporter->endExport();
        $this->assertLessThan(5.0, microtime(true) - $started);
        $this->assertSame(1, $this->driver->executeQuery("UPDATE dbs_customers SET note = 'ok' WHERE id = 1")->affectedRows);
    }

    /**
     * The file is in UTC, but a filter, a search or a key comes from the screen.
     */
    #[TestWith(['+07:00'])]
    #[TestWith(['SYSTEM'])]
    public function test_sql_export_chooses_rows_in_the_time_zone_of_the_session(string $zone): void
    {
        $this->driver->executeQuery("SET SESSION sql_mode = '', time_zone = '{$zone}'");
        $this->driver->executeQuery('CREATE TABLE dbs_stamps (at TIMESTAMP NULL, n INT, PRIMARY KEY (n))');
        $this->driver->executeQuery("INSERT INTO dbs_stamps VALUES ('2024-01-01 00:30:00', 1), ('2024-01-01 12:00:00', 2), ('2023-12-31 23:30:00', 3), (NULL, 4), ('0000-00-00 00:00:00', 5)");
        $exporter = $this->exporter();
        $exporter->beginExport(30);
        $exporter->exportScriptFrame();
        $numbers = $this->stampNumbers(...);
        $where = static fn (FilterOperator $operator, ?string $value = null): TableDataRequest => new TableDataRequest(
            orderBy: [new SortClause('n', SortDirection::Ascending)],
            columns: ['n'],
            filter: new RowFilter([new FilterCondition('at', $operator, $value)]),
        );

        $this->assertSame([1, 2], $numbers($where(FilterOperator::GreaterOrEqual, '2024-01-01 00:00:00')));
        $this->assertSame([1, 2], $numbers($where(FilterOperator::StartsWith, '2024-01-01')));
        $this->assertSame([4], $numbers($where(FilterOperator::IsNull)));
        $this->assertSame([5], $numbers($where(FilterOperator::Equals, '0000-00-00 00:00:00')));
        $this->assertSame([3], $numbers(new TableDataRequest(columns: ['n'], search: '2023-12-31 23:30')));
        $this->assertSame([1], $numbers(new TableDataRequest(columns: ['n']), [['at' => '2024-01-01 00:30:00', 'n' => 1]]));
        $exporter->endExport();

        $exporter->beginExport(30);
        $this->assertSame([1, 2], $numbers($where(FilterOperator::StartsWith, '2024-01-01')), 'Without a script nothing is converted.');
        $exporter->endExport();
    }

    /**
     * @param  list<array<string, scalar>>  $keys
     * @return list<int>
     */
    private function stampNumbers(TableDataRequest $request, array $keys = []): array
    {
        return array_map(
            fn (array $row): int => (int) $this->scalar($row[0]),
            $this->rowsOf($this->exporter()->streamTable($this->table('dbs_stamps'), $request, $keys)),
        );
    }

    /**
     * The statement means what it meant in the query tab.
     */
    public function test_sql_export_runs_a_query_with_the_settings_of_the_session(): void
    {
        $this->driver->executeQuery("SET SESSION sql_mode = 'PIPES_AS_CONCAT,ANSI_QUOTES', time_zone = '+07:00'");
        $driver = $this->driver;
        $this->assertInstanceOf(RowExportInterface::class, $driver);
        $path = (string) tempnam(sys_get_temp_dir(), 'dbs_export_');
        $writer = new SqlWriter($driver->exportLiteral(...), $driver->quoteIdentifier(...));
        $driver->beginExport(30);

        try {
            $writer->open($path);
            (new SqlScript($driver, $writer))->query('copy', static function () use ($driver, $writer): void {
                $stream = $driver->streamQuery("SELECT 'a' || 'b' AS \"text\", @@SESSION.time_zone AS zone, FROM_UNIXTIME(0) AS epoch");
                $writer->startTable('', $stream->columns);

                foreach ($stream->rows as $row) {
                    $writer->row($row);
                }

                $writer->endTable();
            });
            $writer->close();
            $sql = (string) file_get_contents($path);
        } finally {
            $writer->abort();
            $driver->endExport();
            @unlink($path);
        }

        $this->assertStringContainsString("('ab', '+07:00', '1970-01-01 07:00:00')", $sql);
        $this->assertStringNotContainsString("time_zone = '+00:00'", $sql, 'The values are not in UTC.');
    }

    protected function restoreDatabaseName(): string
    {
        return $this->fixtureDatabase().'_r';
    }

    protected function emptyDatabase(): DatabaseDriverInterface
    {
        $name = $this->restoreDatabaseName();
        $this->admin()->exec("DROP DATABASE IF EXISTS `{$name}`");
        $this->admin()->exec("CREATE DATABASE `{$name}` CHARACTER SET latin1");
        $driver = $this->makeDriver();
        $driver->connect($this->config(['database' => $name]));
        $driver->executeQuery("SET SESSION time_zone = '-03:00', sql_mode = 'STRICT_ALL_TABLES,ANSI_QUOTES,NO_ZERO_DATE,NO_BACKSLASH_ESCAPES'");

        return $driver;
    }

    protected function createTypesTable(): void
    {
        $this->driver->executeQuery("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO,ANSI_QUOTES', time_zone = '+05:00'");
        $this->driver->executeQuery("CREATE TABLE dbs_types (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            label VARCHAR(100) DEFAULT 'it''s' COMMENT 'semi; colon''s',
            big BIGINT UNSIGNED, price DECIMAL(20,5), ratio DOUBLE, flag TINYINT(1), bits BIT(8),
            day DATE, moment DATETIME, stamp TIMESTAMP NULL, clock TIME,
            body LONGTEXT, raw BLOB, code VARBINARY(20), choice ENUM('a','b,c'), many SET('x','y'), place POINT,
            doubled DECIMAL(21,5) AS (price * 2) VIRTUAL,
            UNIQUE KEY dbs_types_label (label, big), KEY dbs_types_body (body(10)),
            CHECK (big >= 0)
        ) ENGINE=InnoDB CHARACTER SET utf8mb4 COMMENT='the types'");
        $this->driver->executeQuery(
            "INSERT INTO dbs_types (id, label, big, price, ratio, flag, bits, day, moment, stamp, clock, body, raw, code, choice, many, place) VALUES
             (0, '', 18446744073709551615, 12345678901234.56789, 0.1, 1, b'10000001', '0000-00-00', '0000-00-00 00:00:00', '2024-02-29 23:59:59', '-12:30:00', ?, ?, 'ascii', 'b,c', 'x,y', POINT(1, -2.5)),
             (1, NULL, NULL, -0.00001, -1.7976931348623157e308, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, '', NULL),
             (7, 'gone', 1, 1, 1, 1, 1, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL)",
            ["quote ' double \" back\\slash \\n \r\n\ttab\0nul\x1a ; -- # /* 😀 日本", random_bytes(300)],
        );
        $this->driver->executeQuery('DELETE FROM dbs_types WHERE id = 7');
    }

    protected function createTrigger(): void
    {
        $this->driver->executeQuery("CREATE TRIGGER dbs_touch BEFORE UPDATE ON dbs_customers FOR EACH ROW SET NEW.note = 'touched'");
    }
}
