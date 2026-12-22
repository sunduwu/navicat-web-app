<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\RowExportInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Metadata\RoutineInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\ObjectSavePlan;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Database\Schema\TableDefinition;
use App\Data\Export\SqlExportOptions;
use App\Drivers\PostgreSQL\PostgreSqlDriver;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\ObjectAction;
use App\Enums\SqlExportContent;
use App\Enums\SslMode;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\SchemaChangeRejectedException;
use PDO;

/**
 * PostgreSqlDriver against the server configured as DB_IT_PGSQL_* (.env.testing).
 * Each test creates and drops its own dbstudio_it_* database.
 */
class PostgreSqlDriverTest extends NetworkDriverIntegrationTestCase
{
    use ObjectEditingIntegration;
    use RoutineRunIntegration;
    use RowExportIntegration;
    use RowImportIntegration;
    use ServerMonitorIntegration;
    use SqlExportIntegration;
    use TlsIntegration;

    protected function tlsEnvName(): string
    {
        return 'PGSQL';
    }

    public function test_tls_verify_ca_does_not_check_the_host_name(): void
    {
        $this->assertTrue($this->tlsConnect($this->tlsConfig(SslMode::VerifyCa, ['ca' => 'ca.pem'], host: '127.0.0.1'))->encrypted);
        $this->assertTlsRefused($this->tlsConfig(SslMode::VerifyCa, ['ca' => 'wrong-ca.pem']));
    }

    public function test_tls_client_certificate_is_sent(): void
    {
        $config = $this->tlsConfig(SslMode::VerifyFull, ['ca' => 'ca.pem', 'cert' => 'client.pem', 'key' => 'client.key']);
        $this->tlsConnect($config);

        $driver = new PostgreSqlDriver;
        $driver->connect($config);

        try {
            $result = $driver->executeQuery('SELECT client_dn FROM pg_stat_ssl WHERE pid = pg_backend_pid()');
            $this->assertSame('/CN=dbstudio', $result->rows[0][0] ?? null);
        } finally {
            $driver->disconnect();
        }
    }

    public function test_a_cockroachdb_server_is_refused_as_postgresql(): void
    {
        $host = $this->env('DB_IT_COCKROACH_HOST');

        if ($host === null || $host === '') {
            $this->markTestSkipped('DB_IT_COCKROACH_* are not set in .env.testing.');
        }

        $driver = new PostgreSqlDriver;

        try {
            $driver->connect(new ConnectionConfig(
                id: 'profile:crdb-as-pg',
                type: DatabaseType::PostgreSQL,
                host: $host,
                port: (int) $this->env('DB_IT_COCKROACH_PORT'),
                username: (string) $this->env('DB_IT_COCKROACH_USERNAME'),
                password: (string) $this->env('DB_IT_COCKROACH_PASSWORD'),
                database: 'defaultdb',
                connectTimeoutSeconds: 5,
                queryTimeoutSeconds: 10,
            ));
            $this->fail('A CockroachDB server was accepted as PostgreSQL.');
        } catch (ConnectionFailedException $exception) {
            $this->assertSame('This server is CockroachDB. Edit the connection and choose CockroachDB as its type.', $exception->getMessage());
            $this->assertFalse($driver->isConnected());
        }
    }

    private ?string $database = null;

    protected function makeDriver(): DatabaseDriverInterface
    {
        return new PostgreSqlDriver;
    }

    protected function envPrefix(): string
    {
        return 'DB_IT_PGSQL';
    }

    /** This application reads through a cursor, and PostgreSQL reports only its FETCH. */
    protected function monitoredQueryText(): string
    {
        return 'FETCH FORWARD';
    }

    protected function unknownSessionId(): string
    {
        return '2147480000:1700000000000000';
    }

    public function test_monitor_names_the_blocking_session(): void
    {
        $holder = $this->makeDriver();
        $holder->connect($this->config());

        try {
            $holder->executeQuery('BEGIN');
            $holder->executeQuery('SELECT pg_advisory_xact_lock(90210, 9)');
            $number = explode(':', (string) $holder->sessionId())[0];

            $this->lockedStatement = 'SELECT pg_advisory_xact_lock(90210, 9)';
            $this->withVictim(function (string $id) use ($holder, $number): void {
                for ($try = 0; $try < 20 && $this->monitoredSession($id)?->blockedBy === []; $try++) {
                    usleep(100_000);
                }
                $this->assertSame([$number], $this->monitoredSession($id)?->blockedBy);
                $holder->rollBackTransaction();
            });
        } finally {
            $holder->disconnect();
        }
    }

    private ?string $lockedStatement = null;

    protected function cancellableSlowStatement(): string
    {
        return $this->lockedStatement ?? parent::cancellableSlowStatement();
    }

    protected function requiredExtension(): string
    {
        return 'pdo_pgsql';
    }

    protected function config(array $overrides = []): ConnectionConfig
    {
        return $this->serverConfig($this->fixtureDatabase(), $overrides);
    }

    protected function fixtureDatabase(): string
    {
        return $this->database ??= 'dbstudio_it_pgsql_'.bin2hex(random_bytes(3));
    }

    protected function fixtureSchema(): ?string
    {
        return 'public';
    }

    protected function integerType(): string
    {
        return 'integer';
    }

    protected function slowStatement(): string
    {
        return 'SELECT pg_sleep(4)';
    }

    protected function createFixture(): void
    {
        $name = $this->fixtureDatabase();
        $this->admin('postgres')->exec(sprintf('CREATE DATABASE "%s"', $name));

        $pdo = $this->admin($name);
        $pdo->exec('CREATE TABLE dbs_customers (
            id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
            name varchar(100) NOT NULL,
            email varchar(190) NOT NULL UNIQUE,
            created_at timestamptz NOT NULL DEFAULT now(),
            note text NULL
        )');
        $pdo->exec('CREATE TABLE dbs_orders (
            id serial PRIMARY KEY,
            customer_id integer NOT NULL REFERENCES dbs_customers (id) ON DELETE CASCADE,
            total numeric(10,2) NOT NULL,
            payload bytea NULL
        )');
        $pdo->exec('CREATE INDEX dbs_orders_total_idx ON dbs_orders (total)');
        $pdo->exec('CREATE VIEW dbs_big_customers AS SELECT id, name FROM dbs_customers WHERE id > 1');
        $pdo->exec("INSERT INTO dbs_customers (name, email) VALUES ('Ada', 'ada@example.test'), ('Grace', 'grace@example.test'), ('Edsger', 'edsger@example.test')");
        $pdo->exec("INSERT INTO dbs_orders (customer_id, total, payload) VALUES (1, 10.50, '\\xDEADBEEF')");

        $pdo->exec('CREATE SCHEMA dbs_reporting');
        $pdo->exec('CREATE TABLE dbs_reporting.dbs_daily (day date PRIMARY KEY, amount numeric NOT NULL)');
    }

    protected function dropFixture(): void
    {
        if ($this->database === null || ! str_starts_with($this->database, 'dbstudio_it_')) {
            return;
        }

        $admin = $this->admin('postgres');
        $admin->exec(sprintf(
            "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '%s' AND pid <> pg_backend_pid()",
            $this->database,
        ));
        $admin->exec(sprintf('DROP DATABASE IF EXISTS "%s"', $this->database));
        $admin->exec(sprintf('DROP DATABASE IF EXISTS "%s_r" WITH (FORCE)', $this->database));
    }

    private function admin(string $database): PDO
    {
        $config = $this->serverConfig($database);
        $timeout = $config->connectTimeoutSeconds;

        return new PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=%s;connect_timeout=%d', $config->host, $config->effectivePort(), $database, $timeout),
            $config->username,
            $config->password(),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => $timeout],
        );
    }

    public function test_lists_schemas_and_tables_in_other_schemas(): void
    {
        $schemas = array_map(static fn ($schema): string => $schema->name, $this->driver->getSchemas($this->fixtureDatabase()));

        $this->assertContains('public', $schemas);
        $this->assertContains('dbs_reporting', $schemas);

        $tables = array_map(static fn ($table): string => $table->name, $this->driver->getTables($this->fixtureDatabase(), 'dbs_reporting'));
        $this->assertSame(['dbs_daily'], $tables);

        $columns = $this->driver->getColumns(new TableReference('dbs_daily', 'dbs_reporting', $this->fixtureDatabase()));
        $this->assertSame(['day', 'amount'], array_map(static fn ($column): string => $column->name, $columns));
    }

    public function test_metadata_for_another_database_is_refused(): void
    {
        $this->expectException(DatabaseDriverException::class);

        $this->driver->getTables('postgres');
    }

    public function test_serial_and_identity_columns_are_auto_increment(): void
    {
        $orders = $this->driver->getColumns($this->table('dbs_orders'));

        $this->assertTrue($orders[0]->autoIncrement, 'serial');
    }

    public function test_bigints_beyond_two_to_the_53_stay_exact(): void
    {
        $result = $this->driver->executeQuery('SELECT 9007199254740993::int8 AS big, 9007199254740991::int8 AS safe');

        $this->assertSame(['9007199254740993', 9007199254740991], $result->rows[0]);

        $this->driver->executeQuery('CREATE TABLE dbs_big (id int8 PRIMARY KEY)');
        $this->driver->executeQuery('INSERT INTO dbs_big VALUES (9007199254740993)');
        $page = $this->driver->getTableData($this->table('dbs_big'), new TableDataRequest);

        $this->assertSame([['9007199254740993']], $page->rows);
    }

    public function test_multiple_statements_in_one_call_are_rejected(): void
    {
        $this->expectException(QueryExecutionException::class);

        $this->driver->executeQuery('SELECT 1; DROP TABLE dbs_orders');
    }

    public function test_statements_that_cannot_run_in_a_transaction_still_work(): void
    {
        // CREATE INDEX CONCURRENTLY refuses to run inside a transaction block (25001).
        $result = $this->driver->executeQuery('CREATE INDEX CONCURRENTLY dbs_customers_note_idx ON dbs_customers (note)');

        $this->assertFalse($result->hasResultSet());
        $this->assertContains('dbs_customers_note_idx', array_map(static fn ($index): string => $index->name, $this->driver->getIndexes($this->table('dbs_customers'))));
    }

    public function test_large_results_are_streamed_and_capped(): void
    {
        $result = $this->driver->executeQuery('SELECT g FROM generate_series(1, 1000000) AS g', [], new QueryOptions(maxRows: 5));

        $this->assertCount(5, $result->rows);
        $this->assertTrue($result->truncated);
        $this->assertSame([[1], [2], [3], [4], [5]], $result->rows);
    }

    public function test_failed_statement_does_not_leave_an_aborted_transaction(): void
    {
        try {
            $this->driver->executeQuery('SELECT 1/0');
        } catch (QueryExecutionException $exception) {
            $this->assertSame('22012', $exception->sqlState);
        }

        $this->assertSame(2, $this->firstInt($this->driver->executeQuery('SELECT 2')));
    }

    public function test_cancellation_only_reaches_the_session_that_was_recorded(): void
    {
        $id = (string) $this->driver->sessionId();
        [$pid, $started] = explode(':', $id);

        // Same pid, different start time: a later session that reused the pid.
        $this->assertFalse($this->driver->cancelSession($pid.':'.((int) $started + 1)));

        try {
            $this->driver->cancelSession($pid);
            $this->fail('A bare pid is not accepted.');
        } catch (QueryExecutionException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_unique_constraint_vs_index_drop(): void
    {
        $this->driver->executeQuery('CREATE UNIQUE INDEX dbs_customers_name_uidx ON dbs_customers (name)');
        $before = $this->definition('dbs_customers');
        $kinds = [];

        foreach ($before->indexes as $index) {
            $kinds[$index->name] = $index->constraint;
        }

        $this->assertSame(['dbs_customers_email_key' => true, 'dbs_customers_name_uidx' => false], $kinds);

        $plan = $this->changeTable('dbs_customers', function (array $d): array {
            $d['indexes'] = [];

            return $d;
        });

        $this->assertContains('ALTER TABLE "public"."dbs_customers" DROP CONSTRAINT "dbs_customers_email_key"', $plan->statements);
        $this->assertContains('DROP INDEX "public"."dbs_customers_name_uidx"', $plan->statements);
        $this->assertSame([], $this->definition('dbs_customers')->indexes);
    }

    public function test_text_to_int_conversion_rolls_back_on_bad_row(): void
    {
        $this->driver->executeQuery("UPDATE dbs_customers SET note = '12' WHERE id = 1");
        $this->driver->executeQuery("UPDATE dbs_customers SET note = 'twelve' WHERE id = 2");
        $current = $this->definition('dbs_customers');
        $data = $current->toArray();
        $data['columns'][4]['type'] = 'integer';
        $data['columns'][] = ['name' => 'added', 'type' => 'integer', 'nullable' => true, 'default' => ['kind' => 'none', 'value' => null]];
        $plan = $this->schemaEditor()->planTableChange($current, TableDefinition::fromArray($data, $current->table));

        $result = $this->schemaEditor()->applySchemaPlan($plan, new QueryOptions);

        $this->assertFalse($result->succeeded);
        $this->assertSame([], $result->applied);
        $this->assertSame('text', $this->definition('dbs_customers')->column('note')?->type);
        $this->assertNull($this->definition('dbs_customers')->column('added'), 'Nothing of the plan stays.');
        $this->assertSame('twelve', $this->driver->executeQuery('SELECT note FROM dbs_customers WHERE id = 2')->rows[0][0]);
    }

    public function test_narrowing_a_text_column_fails_instead_of_truncating(): void
    {
        $this->driver->executeQuery("UPDATE dbs_customers SET note = 'Grace Hopper' WHERE id = 2");
        $current = $this->definition('dbs_customers');
        $data = $current->toArray();
        $index = array_search('note', array_column($data['columns'], 'name'), true);
        $data['columns'][$index]['type'] = 'varchar(5)';
        $plan = $this->schemaEditor()->planTableChange($current, TableDefinition::fromArray($data, $current->table));

        $result = $this->schemaEditor()->applySchemaPlan($plan, new QueryOptions);

        $this->assertFalse($result->succeeded, implode("\n", $plan->statements));
        $this->assertStringContainsString('too long', (string) $result->message);
        $this->assertSame('Grace Hopper', $this->driver->executeQuery('SELECT note FROM dbs_customers WHERE id = 2')->rows[0][0]);
    }

    public function test_serial_and_identity_columns_read_as_auto_increment(): void
    {
        $orders = $this->definition('dbs_orders');

        $id = $orders->column('id');
        $this->assertNotNull($id);
        $this->assertTrue($id->autoIncrement);
        $this->assertSame('preserved', $id->default->kind->value);
        $this->assertSame('expression', $this->definition('dbs_customers')->column('created_at')?->default->kind->value);
        $this->assertSame('dbs_orders_pkey', $orders->primaryKeyName);
    }

    private function routine(DatabaseObjectType $kind, string $name): ObjectReference
    {
        $matches = array_values(array_filter(
            $this->driver->getRoutines($this->fixtureDatabase(), 'public'),
            static fn (RoutineInfo $routine): bool => $routine->name === $name && $routine->kind === $kind,
        ));
        $this->assertCount(1, $matches, $name);

        return $this->objectRef($kind, $name, lookupName: $matches[0]->specificName);
    }

    protected function objectFixtures(): array
    {
        $this->driver->executeQuery('CREATE FUNCTION public.dbs_fn(a integer) RETURNS integer LANGUAGE sql AS $$ SELECT a + 1 $$');
        $this->driver->executeQuery('CREATE PROCEDURE public.dbs_proc(a integer) LANGUAGE plpgsql AS $$ BEGIN PERFORM a; END $$');
        $this->driver->executeQuery("CREATE FUNCTION public.dbs_trg_fn() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN NEW.note := 'from trigger'; RETURN NEW; END \$\$");
        $this->driver->executeQuery('CREATE TRIGGER dbs_trg BEFORE INSERT ON public.dbs_customers FOR EACH ROW EXECUTE FUNCTION public.dbs_trg_fn()');
        $this->driver->executeQuery('CREATE MATERIALIZED VIEW public.dbs_mv AS SELECT id, name FROM dbs_customers');

        return [
            $this->objectRef(DatabaseObjectType::View, 'dbs_big_customers'),
            $this->objectRef(DatabaseObjectType::MaterializedView, 'dbs_mv'),
            $this->routine(DatabaseObjectType::Function, 'dbs_fn'),
            $this->routine(DatabaseObjectType::Procedure, 'dbs_proc'),
            $this->routine(DatabaseObjectType::Function, 'dbs_trg_fn'),
            $this->objectRef(DatabaseObjectType::Trigger, 'dbs_trg', 'dbs_customers'),
        ];
    }

    protected function routineFixtures(): array
    {
        $this->driver->executeQuery('CREATE FUNCTION public.dbs_add(a integer, b integer) RETURNS integer LANGUAGE sql AS $$ SELECT a + b $$');
        $this->driver->executeQuery('CREATE FUNCTION public.dbs_echo(s text) RETURNS text LANGUAGE sql AS $$ SELECT s $$');
        $this->driver->executeQuery("CREATE PROCEDURE public.dbs_report(IN p_min integer, OUT p_count integer, INOUT p_tag varchar(20))
            LANGUAGE plpgsql AS \$\$ BEGIN SELECT count(*) INTO p_count FROM dbs_customers WHERE id >= p_min; p_tag := p_tag || '!'; END \$\$");

        return [
            'add' => $this->routine(DatabaseObjectType::Function, 'dbs_add'),
            'echo' => $this->routine(DatabaseObjectType::Function, 'dbs_echo'),
            'report' => $this->routine(DatabaseObjectType::Procedure, 'dbs_report'),
        ];
    }

    private function insertedNote(): ?string
    {
        $this->driver->executeQuery("INSERT INTO dbs_customers (name, email) VALUES ('Trig', 'trig@example.test')");
        $note = $this->driver->executeQuery("SELECT note FROM dbs_customers WHERE email = 'trig@example.test'")->rows[0][0] ?? null;

        return is_string($note) ? $note : null;
    }

    public function test_trigger_function_in_use_is_replaced_in_place(): void
    {
        $this->objectFixtures();
        $function = $this->routine(DatabaseObjectType::Function, 'dbs_trg_fn');
        $definition = (string) $this->objectEditor()->readObjectDefinition($function);

        [$plan, $target, $options] = $this->planObject($function, str_replace("'from trigger'", "'changed'", $definition));
        $this->assertSame('replace', $plan->path);
        $result = $this->objectEditor()->applyObjectPlan($plan, $target, $options);

        $this->assertTrue($result->succeeded, (string) $result->message);
        $this->assertNotNull($this->objectEditor()->readObjectDefinition($this->objectRef(DatabaseObjectType::Trigger, 'dbs_trg', 'dbs_customers')));
        $this->assertSame('changed', $this->insertedNote());
    }

    public function test_changed_arguments_replace_the_old_overload(): void
    {
        $this->objectFixtures();

        $result = $this->saveObject(
            $this->routine(DatabaseObjectType::Function, 'dbs_fn'),
            'CREATE OR REPLACE FUNCTION public.dbs_fn(a integer, b integer) RETURNS integer LANGUAGE sql AS $$ SELECT a + b $$',
        );

        $this->assertTrue($result->succeeded, (string) $result->message);
        $this->assertSame(1, $this->firstInt($this->driver->executeQuery("SELECT COUNT(*) FROM pg_proc WHERE proname = 'dbs_fn'")));
        $this->assertSame(3, $this->firstInt($this->driver->executeQuery('SELECT public.dbs_fn(1, 2)')));
    }

    public function test_view_used_by_another_view_without_or_replace_fails_cleanly(): void
    {
        $this->driver->executeQuery('CREATE VIEW public.dbs_v2 AS SELECT * FROM dbs_big_customers');
        $view = $this->objectRef(DatabaseObjectType::View, 'dbs_big_customers');
        $before = $this->objectEditor()->readObjectDefinition($view);

        $result = $this->saveObject($view, 'CREATE VIEW public.dbs_big_customers AS SELECT id, name FROM dbs_customers WHERE id > 2');

        $this->assertFalse($result->succeeded);
        $this->assertSame(0, $result->failedIndex);
        $this->assertSame([], $result->applied);
        $this->assertSame($before, $this->objectEditor()->readObjectDefinition($view));
    }

    public function test_enable_disable_trigger_and_refresh_matview(): void
    {
        $this->objectFixtures();
        $editor = $this->objectEditor();
        $options = new QueryOptions(timeoutSeconds: 30);
        $trigger = $this->objectRef(DatabaseObjectType::Trigger, 'dbs_trg', 'dbs_customers');
        $enabled = function (): string {
            $value = $this->driver->executeQuery("SELECT tgenabled FROM pg_trigger WHERE tgname = 'dbs_trg'")->rows[0][0] ?? '';

            return is_string($value) ? $value : '';
        };

        $this->assertTrue($this->schemaEditor()->applySchemaPlan($editor->planObjectAction($trigger, ObjectAction::Disable, null), $options)->succeeded);
        $this->assertSame('D', $enabled());
        $this->assertTrue($this->schemaEditor()->applySchemaPlan($editor->planObjectAction($trigger, ObjectAction::Enable, null), $options)->succeeded);
        $this->assertSame('O', $enabled());

        $this->driver->executeQuery("INSERT INTO dbs_customers (name, email) VALUES ('Mv', 'mv@example.test')");
        $this->assertSame(3, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM public.dbs_mv')));
        $refresh = $this->schemaEditor()->applySchemaPlan($editor->planObjectAction($this->objectRef(DatabaseObjectType::MaterializedView, 'dbs_mv'), ObjectAction::Refresh, null), $options);
        $this->assertTrue($refresh->succeeded, (string) $refresh->message);
        $this->assertSame(4, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM public.dbs_mv')));
    }

    public function test_saving_a_disabled_trigger_keeps_it_disabled(): void
    {
        $this->objectFixtures();
        $trigger = $this->objectRef(DatabaseObjectType::Trigger, 'dbs_trg', 'dbs_customers');

        foreach (['DISABLE' => 'D', 'ENABLE ALWAYS' => 'A', 'ENABLE REPLICA' => 'R'] as $state => $flag) {
            $this->driver->executeQuery("ALTER TABLE public.dbs_customers {$state} TRIGGER dbs_trg");
            $definition = (string) $this->objectEditor()->readObjectDefinition($trigger);

            $result = $this->saveObject($trigger, $definition);

            $this->assertTrue($result->succeeded, (string) $result->message);
            $this->assertSame($flag, $this->driver->executeQuery("SELECT tgenabled FROM pg_trigger WHERE tgname = 'dbs_trg'")->rows[0][0] ?? null, $state);
        }
    }

    public function test_new_or_replace_trigger_does_not_overwrite_an_existing_one(): void
    {
        $this->objectFixtures();

        try {
            $this->planObject(null, 'CREATE OR REPLACE TRIGGER dbs_trg AFTER DELETE ON public.dbs_customers FOR EACH ROW EXECUTE FUNCTION public.dbs_trg_fn()');
            $this->fail('Expected object_exists.');
        } catch (SchemaChangeRejectedException $exception) {
            $this->assertSame('object_exists', $exception->errorCode());
        }
    }

    public function test_changed_arguments_do_not_overwrite_another_overload(): void
    {
        $this->objectFixtures();
        $function = $this->routine(DatabaseObjectType::Function, 'dbs_fn');
        $this->driver->executeQuery('CREATE FUNCTION public.dbs_fn(a text) RETURNS integer LANGUAGE sql AS $$ SELECT 99 $$');

        $result = $this->saveObject($function, 'CREATE OR REPLACE FUNCTION public.dbs_fn(a text) RETURNS integer LANGUAGE sql AS $$ SELECT 5 $$');

        $this->assertFalse($result->succeeded);
        $this->assertSame('object_exists', $result->errorCode);
        $this->assertSame([], $result->applied);
        $this->assertSame(99, $this->firstInt($this->driver->executeQuery("SELECT public.dbs_fn('x'::text)")));
        $this->assertSame(2, $this->firstInt($this->driver->executeQuery('SELECT public.dbs_fn(1)')));
    }

    public function test_bodies_with_placeholder_characters_round_trip(): void
    {
        $this->driver->executeQuery('CREATE FUNCTION public.dbs_odd_a() RETURNS integer LANGUAGE sql AS $$ SELECT 1 $$');
        $function = $this->routine(DatabaseObjectType::Function, 'dbs_odd_a');
        $sql = "CREATE OR REPLACE FUNCTION public.dbs_odd_a() RETURNS integer LANGUAGE plpgsql AS \$\$ DECLARE a int[] := '{4,5,6}'; lo int := 2; hi int := 3; -- don't?\nBEGIN IF '{\"k\":1}'::jsonb ? 'k' THEN RETURN (SELECT sum(x) FROM unnest(a[lo:hi]) x); END IF; RETURN 0; END \$\$";

        $result = $this->saveObject($function, $sql);

        $this->assertTrue($result->succeeded, (string) $result->message);
        $this->assertStringContainsString('a[lo:hi]', (string) $this->objectEditor()->readObjectDefinition($function));
        $this->assertSame(11, $this->firstInt($this->driver->executeQuery('SELECT public.dbs_odd_a()')));

        $view = $this->saveObject(null, "CREATE VIEW public.dbs_odd_v AS SELECT '{\"k\":1}'::jsonb ? 'k' AS has");
        $this->assertTrue($view->succeeded, (string) $view->message);
    }

    public function test_query_bodies_with_placeholder_characters_are_stored_as_written(): void
    {
        $body = " DECLARE a int[] := '{4,5,6}'; lo int := 2; hi int := 3; -- don't? ??\nBEGIN IF '{\"k\":1}'::jsonb ? 'k' AND 'a\\b' <> '' THEN RETURN (SELECT sum(x) FROM unnest(a[lo:hi]) x); END IF; RETURN 0; END ";

        $this->driver->executeQuery('CREATE FUNCTION public.dbs_odd_q() RETURNS integer LANGUAGE plpgsql AS $$'.$body.'$$');

        $this->assertSame($body, $this->driver->executeQuery("SELECT prosrc FROM pg_proc WHERE proname = 'dbs_odd_q'")->rows[0][0] ?? null);
        $this->assertSame(11, $this->firstInt($this->driver->executeQuery('SELECT public.dbs_odd_q()')));
    }

    public function test_question_mark_operators_and_slices_run_as_written(): void
    {
        $sql = "SELECT '{\"k\":1}'::jsonb ? 'k', '{\"k\":1}'::jsonb ?? 'k', (ARRAY[4,5,6])[2:3]::text, (SELECT (ARRAY[4,5,6])[lo:hi]::text FROM (VALUES (1, 2)) v(lo, hi)), \$\$it's ? :x\$\$, 'C:\\'";
        $expected = [[true, true, '{5,6}', '{4,5}', "it's ? :x", 'C:\\']];

        $this->assertSame($expected, $this->driver->executeQuery($sql)->rows);
        $this->assertSame($expected, $this->driver->executeQuery($sql, [], new QueryOptions(readOnly: true))->rows);

        // Not a cursor: rows come from the statement itself.
        $this->driver->executeQuery('CREATE TABLE public.dbs_odd_t (has boolean)');
        $this->assertSame([[true]], $this->driver->executeQuery("INSERT INTO public.dbs_odd_t VALUES ('{\"k\":1}'::jsonb ? 'k') RETURNING has")->rows);

        $this->driver->executeQuery('BEGIN');
        $this->assertSame($expected, $this->driver->executeQuery($sql)->rows);
        $this->driver->executeQuery('COMMIT');
    }

    public function test_placeholder_characters_do_not_let_a_second_statement_through(): void
    {
        foreach ([false, true] as $readOnly) {
            try {
                $this->driver->executeQuery("SELECT '{}'::jsonb ? 'k'; COMMIT; DROP TABLE public.dbs_customers CASCADE", [], new QueryOptions(readOnly: $readOnly));
                $this->fail('Expected the statement to be refused.');
            } catch (QueryExecutionException) {
                $this->assertSame(1, $this->firstInt($this->driver->executeQuery("SELECT COUNT(*) FROM pg_class WHERE relname = 'dbs_customers'")));
            }
        }
    }

    public function test_placeholder_path_still_runs_one_statement_only(): void
    {
        $target = $this->objectRef(DatabaseObjectType::View, 'dbs_odd_v');
        $plan = new ObjectSavePlan(["CREATE VIEW public.dbs_odd_v AS SELECT '{}'::jsonb ? 'k' AS has; DROP TABLE public.dbs_customers CASCADE"], [], true, 'create');

        $result = $this->objectEditor()->applyObjectPlan($plan, $target, new QueryOptions(timeoutSeconds: 30));

        $this->assertFalse($result->succeeded);
        $this->assertSame(1, $this->firstInt($this->driver->executeQuery("SELECT COUNT(*) FROM pg_class WHERE relname = 'dbs_customers'")));
        $this->assertFalse($this->objectEditor()->objectExists($target));
    }

    public function test_view_with_triggers_is_not_dropped_by_a_save(): void
    {
        $this->objectFixtures();
        $this->driver->executeQuery('CREATE TRIGGER dbs_vtrg INSTEAD OF INSERT ON public.dbs_big_customers FOR EACH ROW EXECUTE FUNCTION public.dbs_trg_fn()');
        $view = $this->objectRef(DatabaseObjectType::View, 'dbs_big_customers');
        $definition = (string) $this->objectEditor()->readObjectDefinition($view);

        try {
            $this->planObject($view, str_replace('CREATE OR REPLACE', 'CREATE', $definition));
            $this->fail('Expected unsupported_change.');
        } catch (SchemaChangeRejectedException $exception) {
            $this->assertSame('unsupported_change', $exception->errorCode());
        }

        $this->assertTrue($this->saveObject($view, $definition)->succeeded);
        $this->assertTrue($this->objectEditor()->objectExists($this->objectRef(DatabaseObjectType::Trigger, 'dbs_vtrg', 'dbs_big_customers')));
    }

    public function test_result_names_the_saved_overload(): void
    {
        $this->objectFixtures();
        $function = $this->routine(DatabaseObjectType::Function, 'dbs_fn');
        $this->driver->executeQuery('CREATE FUNCTION public.dbs_fn(a text) RETURNS integer LANGUAGE sql AS $$ SELECT 99 $$');

        $same = $this->saveObject($function, 'CREATE OR REPLACE FUNCTION public.dbs_fn(a integer) RETURNS integer LANGUAGE sql AS $$ SELECT a + 5 $$');
        $this->assertSame($function->lookupName, $same->routineId);

        $recreated = $this->saveObject($function, 'CREATE FUNCTION public.dbs_fn(a integer) RETURNS integer LANGUAGE sql AS $$ SELECT a + 6 $$');
        $this->assertTrue($recreated->succeeded, (string) $recreated->message);
        $this->assertNotNull($recreated->routineId);
        $this->assertNotSame($function->lookupName, $recreated->routineId);
        $this->assertNotNull($this->objectEditor()->readObjectDefinition($this->objectRef(DatabaseObjectType::Function, 'dbs_fn', lookupName: $recreated->routineId)));
    }

    public function test_query_export_cannot_write_through_a_function_or_procedure(): void
    {
        $this->driver->executeQuery('CREATE FUNCTION dbs_sneak() RETURNS integer LANGUAGE plpgsql AS $$ BEGIN DELETE FROM dbs_orders; RETURN 1; END $$');
        $this->assertExportRefused('SELECT dbs_sneak()');
        $this->assertExportRefused('WITH gone AS (DELETE FROM dbs_orders RETURNING id) SELECT * FROM gone');
        $this->assertExportRefused('DELETE FROM dbs_orders RETURNING id');
        $this->assertExportRefused("SELECT set_config('transaction_read_only', 'off', false), dbs_sneak()");

        $this->driver->executeQuery('CREATE PROCEDURE dbs_sneak_out() LANGUAGE plpgsql AS $$ BEGIN COMMIT; DELETE FROM dbs_orders; END $$');
        $this->assertExportRefused('CALL dbs_sneak_out()');
    }

    public function test_query_export_runs_statements_a_cursor_cannot(): void
    {
        $exporter = $this->exporter();
        $exporter->beginExport(30);
        $this->assertNotSame([], $this->rowsOf($exporter->streamQuery('EXPLAIN SELECT * FROM dbs_customers')));
        $this->assertNotSame([], $this->rowsOf($exporter->streamQuery('SHOW search_path')));
        $exporter->endExport();
    }

    public function test_export_fails_when_the_connection_dies_half_way(): void
    {
        $this->createNumbers(60000);
        $exporter = $this->exporter();
        $session = (string) $this->driver->sessionId();
        $exporter->beginExport(30);
        $this->expectException(DatabaseDriverException::class);

        foreach ($exporter->streamTable($this->table('dbs_numbers'), new TableDataRequest)->rows as $index => $row) {
            if ($index === 0) {
                $this->admin($this->fixtureDatabase())->exec('SELECT pg_terminate_backend('.(int) $session.')');
            }
        }
    }

    protected function restoreDatabaseName(): string
    {
        return $this->fixtureDatabase().'_r';
    }

    protected function emptyDatabase(): DatabaseDriverInterface
    {
        $name = $this->restoreDatabaseName();
        $admin = $this->admin('postgres');
        $admin->exec(sprintf('DROP DATABASE IF EXISTS "%s" WITH (FORCE)', $name));
        $admin->exec(sprintf('CREATE DATABASE "%s"', $name));
        $driver = $this->makeDriver();
        $driver->connect($this->config(['database' => $name]));
        $driver->executeQuery("SET datestyle = 'SQL, DMY'");
        $driver->executeQuery("SET intervalstyle = 'sql_standard'");
        $driver->executeQuery("SET timezone = 'Asia/Tokyo'");

        return $driver;
    }

    protected function createTypesTable(): void
    {
        $this->driver->executeQuery('CREATE TABLE dbs_types (
            id integer GENERATED ALWAYS AS IDENTITY (INCREMENT BY 1 CACHE 5) PRIMARY KEY,
            label varchar(100) DEFAULT \'it\'\'s\',
            "Odd ""name""" numeric(20) CONSTRAINT dbs_types_positive CHECK ("Odd ""name""" > -2),
            price numeric(20,5), ratio double precision, small real, flag boolean NOT NULL DEFAULT true,
            day date, moment timestamp(3), stamp timestamptz, clock time, span interval,
            body text COLLATE "C", raw bytea, doc jsonb, tags text[], net inet, uid uuid, numbers int4range, bits bit(8),
            doubled numeric GENERATED ALWAYS AS (price * 2) STORED,
            CONSTRAINT dbs_types_label UNIQUE (label, price)
        )');
        $this->driver->executeQuery('CREATE INDEX dbs_types_lower ON dbs_types (lower(label) DESC) WHERE flag');
        $this->driver->executeQuery("COMMENT ON COLUMN dbs_types.label IS 'semi; colon''s'");
        $this->driver->executeQuery("COMMENT ON TABLE dbs_types IS 'the types'");
        $this->driver->executeQuery(
            "INSERT INTO dbs_types (id, label, \"Odd \"\"name\"\"\", price, ratio, small, flag, day, moment, stamp, clock, span, body, raw, doc, tags, net, uid, numbers, bits)
             OVERRIDING SYSTEM VALUE VALUES
             (1, '', 12345678901234567890, 12345678901234.56789, 0.1, 16777217, false, '2024-02-29', '2024-02-29 23:59:59.123', '2024-03-31 01:30:00+02', '23:59:59.5', '-1 year 2 days -03:00:01', ?, '\\x00ff27', '{\"a\": \"b''\\\\n\"}', ARRAY['a,b', 'c\"d', NULL, '{}'], '10.0.0.0/8', 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11', '[1,5)', B'10000001'),
             (2, NULL, NULL, 'NaN', '-Infinity', '-0', true, 'infinity', NULL, NULL, NULL, NULL, '', '', 'null', '{}', NULL, NULL, 'empty', NULL)",
            ["quote ' double \" back\\slash \\n \r\n\ttab ; -- /* \$\$ 😀 日本 ? :x"],
        );
        $this->driver->executeQuery("SELECT setval(pg_get_serial_sequence('dbs_types', 'id'), 7)");
    }

    protected function createTrigger(): void
    {
        $this->driver->executeQuery('CREATE FUNCTION dbs_touch_fn() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RETURN NEW; END $$');
        $this->driver->executeQuery('CREATE TRIGGER dbs_touch BEFORE UPDATE ON dbs_customers FOR EACH ROW EXECUTE PROCEDURE dbs_touch_fn()');
    }

    public function test_sql_export_reports_what_only_postgresql_has(): void
    {
        $this->driver->executeQuery("CREATE TYPE dbs_reporting.mood AS ENUM ('ok')");
        $this->driver->executeQuery('CREATE SEQUENCE dbs_shared_seq');
        $this->driver->executeQuery("CREATE TABLE dbs_special (id integer DEFAULT nextval('dbs_shared_seq'), m dbs_reporting.mood, ms dbs_reporting.mood[]) PARTITION BY RANGE (id)");
        $this->driver->executeQuery('CREATE TABLE dbs_special_1 PARTITION OF dbs_special FOR VALUES FROM (0) TO (100)');
        $this->driver->executeQuery('ALTER TABLE dbs_special ENABLE ROW LEVEL SECURITY');
        $this->driver->executeQuery('GRANT SELECT ON dbs_special TO PUBLIC');
        $this->driver->executeQuery('CREATE TABLE dbs_heir (extra integer) INHERITS (dbs_customers)');

        [$sql, $omitted] = $this->sqlExport(['dbs_special', 'dbs_heir']);
        $this->assertEqualsCanonicalizing([
            'The column "id" of "dbs_special" takes its default from the sequence public.dbs_shared_seq, which is not in the file.',
            'The column "m" of "dbs_special" has the type dbs_reporting.mood, which is not in the file.',
            'The column "ms" of "dbs_special" has the type dbs_reporting.mood[], which is not in the file.',
            '"dbs_special" is partitioned: the file creates one plain table with the rows of every partition.',
            'The row-level security of "dbs_special" is not in the file.',
            'The privileges on "dbs_special" are not in the file.',
            '"dbs_heir" inherits from another table: the file creates it as a plain table.',
        ], $omitted);
        $this->assertStringNotContainsString('PARTITION', strtoupper((string) preg_replace('/^--.*$/m', '', $sql)));
    }

    public function test_exported_data_never_lowers_a_sequence(): void
    {
        [$structure] = $this->sqlExport(['dbs_customers'], new SqlExportOptions(SqlExportContent::Structure));
        [$data] = $this->sqlExport(['dbs_customers'], new SqlExportOptions(SqlExportContent::Data));
        $target = $this->emptyDatabase();
        $this->runScript($target, $structure);
        $target->executeQuery("SELECT setval(pg_get_serial_sequence('dbs_customers', 'id'), 90000)");
        $this->runScript($target, $data);
        $target->executeQuery("INSERT INTO dbs_customers (name, email) VALUES ('next', 'next@example.test')");
        $this->assertGreaterThan(90000, $this->firstInt($target->executeQuery("SELECT id FROM dbs_customers WHERE name = 'next'")));
        $target->disconnect();
    }

    /**
     * PostgreSQL keeps one hidden key per partition of the referenced table.
     */
    public function test_sql_export_of_a_key_to_a_partitioned_table(): void
    {
        $this->driver->executeQuery('CREATE TABLE dbs_parts (id integer PRIMARY KEY) PARTITION BY RANGE (id)');
        $this->driver->executeQuery('CREATE TABLE dbs_parts_1 PARTITION OF dbs_parts FOR VALUES FROM (0) TO (10)');
        $this->driver->executeQuery('CREATE TABLE dbs_parts_2 PARTITION OF dbs_parts FOR VALUES FROM (10) TO (20)');
        $this->driver->executeQuery('CREATE TABLE dbs_uses (part_id integer REFERENCES dbs_parts (id))');
        $this->driver->executeQuery('CREATE TABLE dbs_split (part_id integer REFERENCES dbs_parts (id)) PARTITION BY RANGE (part_id)');
        $this->driver->executeQuery('CREATE TABLE dbs_split_1 PARTITION OF dbs_split FOR VALUES FROM (0) TO (20)');
        $this->driver->executeQuery('INSERT INTO dbs_parts VALUES (1), (11)');
        $this->driver->executeQuery('INSERT INTO dbs_uses VALUES (1), (11)');

        [$sql] = $this->sqlExport(['dbs_uses', 'dbs_parts', 'dbs_split_1']);
        $this->assertSame(2, substr_count($sql, 'FOREIGN KEY'), 'One for each table, also the one a partition inherits.');
        $target = $this->emptyDatabase();
        $this->runScript($target, $sql);
        $this->assertSame(2, $this->firstInt($target->executeQuery('SELECT COUNT(*) FROM dbs_uses')));
        $target->disconnect();
    }

    public function test_sql_export_names_the_schema(): void
    {
        $this->assertInstanceOf(RowExportInterface::class, $this->driver);
        $this->driver->beginExport(30);
        $structure = $this->driver->tableStructure(new TableReference('dbs_daily', 'dbs_reporting', $this->fixtureDatabase()));
        $this->assertSame('"dbs_reporting"."dbs_daily"', $structure->target);
        $this->assertStringStartsWith('CREATE TABLE "dbs_reporting"."dbs_daily" (', $structure->create[0]);
        $this->assertCount(3, $this->rowsOf($this->driver->streamQuery('SELECT * FROM dbs_customers')), 'The search path is as before.');
        $this->driver->endExport();
    }
}
