<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\RecordEditorInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Export\RawBytes;
use App\Data\Database\Import\ImportBatchResult;
use App\Data\Database\Metadata\RoutineInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\RoutineParameter;
use App\Data\Database\Query\BinaryValue;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\SortClause;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Database\Records\DataColumn;
use App\Data\Database\Records\RowChange;
use App\Data\Database\Schema\TableDefinition;
use App\Data\Import\MissingValue;
use App\Drivers\SQLServer\SqlServerDriver;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\DuplicateAction;
use App\Enums\MaintenanceAction;
use App\Enums\ObjectAction;
use App\Enums\SortDirection;
use App\Exceptions\Database\AuthenticationFailedException;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\RowRejectedException;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Exceptions\Database\UnsupportedFeatureException;
use App\Exceptions\Export\ExportFailedException;
use App\Support\Sql\SqlDialect;
use App\Support\Sql\SqlFileReader;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * SqlServerDriver against the SQL Server configured as DB_IT_SQLSRV_* (.env.testing).
 * Run with -d extension=pdo_sqlsrv (on Windows the DLL name, e.g. pdo_sqlsrv_82_ts_x64).
 */
class SqlServerDriverTest extends NetworkDriverIntegrationTestCase
{
    use ObjectEditingIntegration;
    use RoutineRunIntegration;
    use RowExportIntegration;
    use RowImportIntegration;
    use ServerMonitorIntegration;
    use SqlExportIntegration;

    private const READ_ONLY_REFUSAL = 'SQL Server cannot run a statement in read-only mode. Running SQL here needs the Modify records or Modify schemas permission.';

    private ?string $database = null;

    protected function makeDriver(): DatabaseDriverInterface
    {
        return new SqlServerDriver;
    }

    protected function envPrefix(): string
    {
        return 'DB_IT_SQLSRV';
    }

    protected function unknownSessionId(): string
    {
        return '32000:1700000000000';
    }

    protected function requiredExtension(): string
    {
        return 'pdo_sqlsrv';
    }

    protected function childPhpArguments(): array
    {
        return ['-d', 'extension='.($this->env('DB_IT_SQLSRV_EXTENSION') ?: 'pdo_sqlsrv_82_ts_x64')];
    }

    protected function config(array $overrides = []): ConnectionConfig
    {
        return $this->serverConfig($this->fixtureDatabase(), $overrides);
    }

    protected function fixtureDatabase(): string
    {
        return $this->database ??= 'dbstudio_it_sqlsrv_'.bin2hex(random_bytes(3));
    }

    protected function fixtureSchema(): ?string
    {
        return 'dbo';
    }

    protected function integerType(): string
    {
        return 'int';
    }

    protected function slowStatement(): string
    {
        return "WAITFOR DELAY '00:00:04'";
    }

    protected function readWriteTransactionStatement(): string
    {
        return 'BEGIN TRANSACTION';
    }

    protected function createFixture(): void
    {
        $name = $this->fixtureDatabase();
        $this->admin('master')->exec(sprintf('CREATE DATABASE [%s]', $name));

        $pdo = $this->admin($name);
        $pdo->exec('CREATE TABLE dbs_customers (
            id int IDENTITY(1,1) PRIMARY KEY,
            name nvarchar(100) NOT NULL,
            email nvarchar(190) NOT NULL UNIQUE,
            created_at datetime2 NOT NULL DEFAULT SYSDATETIME(),
            note nvarchar(max) NULL
        )');
        $pdo->exec('CREATE TABLE dbs_orders (
            id int IDENTITY(1,1) PRIMARY KEY,
            customer_id int NOT NULL REFERENCES dbs_customers (id) ON DELETE CASCADE,
            total decimal(10,2) NOT NULL,
            payload varbinary(max) NULL
        )');
        $pdo->exec('CREATE INDEX dbs_orders_total_idx ON dbs_orders (total)');
        $pdo->exec('CREATE VIEW dbs_big_customers AS SELECT id, name FROM dbs_customers WHERE id > 1');
        $pdo->exec("INSERT INTO dbs_customers (name, email) VALUES (N'Ada', N'ada@example.test'), (N'Grace', N'grace@example.test'), (N'Edsger', N'edsger@example.test')");
        $pdo->exec('INSERT INTO dbs_orders (customer_id, total, payload) VALUES (1, 10.50, 0xDEADBEEF)');
        $pdo->exec('CREATE SCHEMA dbs_reporting');
        $pdo->exec('CREATE TABLE dbs_reporting.dbs_daily (day date PRIMARY KEY, amount decimal(18,2) NOT NULL)');
    }

    protected function dropFixture(): void
    {
        if ($this->database === null || ! str_starts_with($this->database, 'dbstudio_it_')) {
            return;
        }

        $admin = $this->admin('master');

        foreach ([$this->database, $this->database.'_r'] as $name) {
            $admin->exec(sprintf(
                "IF DB_ID(N'%1\$s') IS NOT NULL BEGIN ALTER DATABASE [%1\$s] SET SINGLE_USER WITH ROLLBACK IMMEDIATE; DROP DATABASE [%1\$s]; END",
                $name,
            ));
        }
    }

    private function admin(string $database): PDO
    {
        $config = $this->serverConfig($database);

        return new PDO(
            sprintf('sqlsrv:Server=tcp:%s,%d;Database=%s;Encrypt=yes;TrustServerCertificate=yes;LoginTimeout=5', $config->host, $config->effectivePort(), $database),
            $config->username,
            $config->password(),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    public function test_reports_the_sql_server_engine(): void
    {
        $this->assertSame(DatabaseType::SQLServer, $this->driver->type());
        $this->assertStringContainsString('SQL Server', (string) $this->driver->serverVersion());
    }

    public function test_read_only_mode_blocks_writes_and_ddl_then_restores(): void
    {
        foreach (['SELECT COUNT(*) FROM dbs_customers', "UPDATE dbs_customers SET note = 'x'"] as $sql) {
            try {
                $this->driver->executeQuery($sql, [], new QueryOptions(readOnly: true));
                $this->fail('SQL Server ran a statement in read-only mode: '.$sql);
            } catch (UnsupportedFeatureException $exception) {
                $this->assertSame(self::READ_ONLY_REFUSAL, $exception->getMessage());
            }
        }

        $this->assertSame(0, $this->firstInt($this->driver->executeQuery("SELECT COUNT(*) FROM dbs_customers WHERE note = 'x'")));
        $this->assertSame(1, $this->driver->executeQuery("UPDATE dbs_customers SET note = 'rw' WHERE id = 1")->affectedRows);
    }

    public function test_read_only_statements_cannot_open_a_transaction(): void
    {
        $this->expectException(UnsupportedFeatureException::class);

        $this->driver->executeQuery('BEGIN TRANSACTION', [], new QueryOptions(readOnly: true));
    }

    public function test_table_pages_are_read_for_read_only_users(): void
    {
        $page = $this->driver->getTableData($this->table('dbs_customers'), new TableDataRequest(perPage: 2), new QueryOptions(maxRows: 2, readOnly: true));

        $this->assertCount(2, $page->rows);
        $this->assertTrue($page->truncated);
    }

    public function test_user_transactions_commit_and_roll_back(): void
    {
        $driver = $this->driver;
        $notes = fn (string $note): int => $this->firstInt($driver->executeQuery('SELECT COUNT(*) FROM dbs_customers WHERE note = ?', [$note]));

        $driver->executeQuery('BEGIN TRANSACTION');
        $this->assertTrue($driver->inTransaction());
        $driver->executeQuery("UPDATE dbs_customers SET note = 'tx' WHERE id = 1");
        $driver->executeQuery('ROLLBACK');
        $this->assertFalse($driver->inTransaction());
        $this->assertSame(0, $notes('tx'));

        $driver->executeQuery('BEGIN TRAN');
        $driver->executeQuery("UPDATE dbs_customers SET note = 'kept' WHERE id <= 2");
        $driver->executeQuery('COMMIT');
        $this->assertSame(2, $notes('kept'));

        $driver->executeQuery('BEGIN TRANSACTION');
        $driver->executeQuery("UPDATE dbs_customers SET note = 'open' WHERE id = 3");
        $driver->rollBackTransaction();
        $this->assertFalse($driver->inTransaction());
        $this->assertSame(0, $notes('open'));
    }

    public function test_a_batch_returns_every_result_set(): void
    {
        $result = $this->driver->executeQuery("SET NOCOUNT OFF;\nUPDATE dbs_customers SET note = 'b' WHERE id = 1;\nSELECT id FROM dbs_customers ORDER BY id;\nSELECT N'second' AS label;\nPRINT 'done'");

        $this->assertSame([[1], [2], [3]], $result->rows);
        $this->assertCount(1, $result->moreResults);
        $this->assertSame([['second']], $result->moreResults[0]->rows);
        $this->assertSame(1, $result->affectedRows);
        $this->assertContains('done', $result->messages);
    }

    public function test_values_keep_their_exact_text_and_types(): void
    {
        $row = $this->driver->executeQuery("SELECT CAST(9007199254740993 AS bigint), CAST(42 AS bigint), CAST(1 AS bit), CAST(2.25 AS money), CAST(1.5 AS float), N'é漢', 0xDEADBEEF, CAST(NULL AS int)")->rows[0];

        $this->assertSame('9007199254740993', $row[0]);
        $this->assertSame(42, $row[1]);
        $this->assertTrue($row[2]);
        $this->assertSame('2.2500', $row[3]);
        $this->assertSame('1.5', $row[4], 'float as the server writes it');
        $this->assertSame('é漢', $row[5]);
        $this->assertInstanceOf(BinaryValue::class, $row[6]);
        $this->assertSame(4, $row[6]->sizeBytes);
        $this->assertNull($row[7]);
    }

    public function test_system_databases_and_schemas_are_flagged(): void
    {
        $databases = [];

        foreach ($this->driver->getDatabases() as $database) {
            $databases[$database->name] = $database;
        }

        $this->assertTrue($databases['master']->isSystem);
        $this->assertTrue($databases['tempdb']->isSystem);
        $this->assertFalse($databases[$this->fixtureDatabase()]->isSystem);
        $this->assertNotNull($databases[$this->fixtureDatabase()]->collation);

        $schemas = [];

        foreach ($this->driver->getSchemas($this->fixtureDatabase()) as $schema) {
            $schemas[$schema->name] = $schema;
        }

        $this->assertTrue($schemas['sys']->isSystem);
        $this->assertTrue($schemas['INFORMATION_SCHEMA']->isSystem);
        $this->assertTrue($schemas['db_owner']->isSystem);
        $this->assertFalse($schemas['dbo']->isSystem);
        $this->assertFalse($schemas['dbs_reporting']->isSystem);

        $daily = $this->driver->getTables($this->fixtureDatabase(), 'dbs_reporting');
        $this->assertSame(['dbs_daily'], array_map(static fn ($table): string => $table->name, $daily));
        $this->assertSame(['day', 'amount'], array_map(static fn ($column): string => $column->name, $this->driver->getColumns(new TableReference('dbs_daily', 'dbs_reporting', $this->fixtureDatabase()))));
    }

    public function test_reads_native_types_identity_computed_defaults_and_descriptions(): void
    {
        $this->driver->executeQuery("CREATE TABLE dbs_meta (
            id bigint IDENTITY(10, 5) NOT NULL CONSTRAINT pk_dbs_meta PRIMARY KEY,
            label nvarchar(50) NOT NULL,
            code varchar(max) COLLATE Latin1_General_CS_AS NULL,
            qty int NOT NULL,
            price decimal(12,2) NOT NULL,
            total AS (qty * price),
            status nchar(3) NULL CONSTRAINT df_dbs_meta_status DEFAULT N'new',
            seen datetime2(3) NULL,
            raw varbinary(16) NULL
        )");
        $this->driver->executeQuery("EXEC sys.sp_addextendedproperty N'MS_Description', N'Meta rows', N'SCHEMA', N'dbo', N'TABLE', N'dbs_meta'");
        $this->driver->executeQuery("EXEC sys.sp_addextendedproperty N'MS_Description', N'Shown name', N'SCHEMA', N'dbo', N'TABLE', N'dbs_meta', N'COLUMN', N'label'");

        $columns = [];

        foreach ($this->driver->getColumns($this->table('dbs_meta')) as $column) {
            $columns[$column->name] = $column;
        }

        $this->assertSame('bigint', $columns['id']->dataType);
        $this->assertTrue($columns['id']->autoIncrement);
        $this->assertTrue($columns['id']->primaryKey);
        $this->assertSame('nvarchar(50)', $columns['label']->dataType);
        $this->assertSame(50, $columns['label']->length);
        $this->assertSame('Shown name', $columns['label']->comment);
        $this->assertSame('varchar(max)', $columns['code']->dataType);
        $this->assertSame('Latin1_General_CS_AS', $columns['code']->collation);
        $this->assertSame('decimal(12,2)', $columns['price']->dataType);
        $this->assertSame([12, 2], [$columns['price']->precision, $columns['price']->scale]);
        $this->assertStringContainsString('[qty]*[price]', (string) $columns['total']->generationExpression);
        $this->assertNull($columns['total']->defaultExpression);
        $this->assertSame("(N'new')", $columns['status']->defaultExpression);
        $this->assertSame('nchar(3)', $columns['status']->dataType);
        $this->assertSame('datetime2(3)', $columns['seen']->dataType);
        $this->assertSame('varbinary(16)', $columns['raw']->dataType);

        $tables = [];

        foreach ($this->driver->getTables($this->fixtureDatabase(), 'dbo') as $table) {
            $tables[$table->name] = $table;
        }

        $this->assertSame('Meta rows', $tables['dbs_meta']->comment);
        $this->assertSame(3, $tables['dbs_customers']->rowEstimate);
        $this->assertNull($tables['dbs_big_customers']->rowEstimate);
    }

    public function test_indexes_report_clustering_included_columns_and_filters(): void
    {
        $this->driver->executeQuery('CREATE INDEX dbs_orders_filtered_idx ON dbs_orders (customer_id, total) INCLUDE (payload) WHERE total > 100');

        $indexes = [];

        foreach ($this->driver->getIndexes($this->table('dbs_orders')) as $index) {
            $indexes[$index->name] = $index;
        }

        $primary = array_values(array_filter($indexes, static fn ($index): bool => $index->primary))[0];
        $this->assertSame('CLUSTERED', $primary->method);

        $filtered = $indexes['dbs_orders_filtered_idx'];
        $this->assertSame(['customer_id', 'total'], $filtered->columns);
        $this->assertSame(['payload'], $filtered->included);
        $this->assertSame('NONCLUSTERED', $filtered->method);
        $this->assertSame('([total]>(100))', $filtered->predicate);
        $this->assertSame([], $indexes['dbs_orders_total_idx']->included);
    }

    public function test_lists_routines_and_triggers_with_their_definitions(): void
    {
        $this->driver->executeQuery("CREATE PROCEDURE dbs_proc @limit int, @label nvarchar(20) OUTPUT AS BEGIN SET @label = N'x'; SELECT TOP (@limit) id FROM dbs_customers; END");
        $this->driver->executeQuery('CREATE FUNCTION dbs_double (@value decimal(10,2)) RETURNS decimal(12,2) AS BEGIN RETURN @value * 2; END');
        $this->driver->executeQuery('CREATE FUNCTION dbs_rows (@min int) RETURNS TABLE AS RETURN (SELECT id FROM dbs_customers WHERE id >= @min)');
        $this->driver->executeQuery('CREATE PROCEDURE dbs_secret WITH ENCRYPTION AS SELECT 1');
        $this->driver->executeQuery('CREATE TRIGGER dbs_customers_touch ON dbs_customers AFTER INSERT, UPDATE AS BEGIN SET NOCOUNT ON; END');
        $this->driver->executeQuery('CREATE TRIGGER dbs_big_customers_block ON dbs_big_customers INSTEAD OF DELETE AS BEGIN SET NOCOUNT ON; END');
        $this->driver->executeQuery('DISABLE TRIGGER dbs_big_customers_block ON dbs_big_customers');

        $routines = [];

        foreach ($this->driver->getRoutines($this->fixtureDatabase(), 'dbo') as $routine) {
            $routines[$routine->name] = $routine;
        }

        $this->assertSame(['dbs_double', 'dbs_proc', 'dbs_rows', 'dbs_secret'], array_keys($routines));
        $this->assertSame(DatabaseObjectType::Procedure, $routines['dbs_proc']->kind);
        $this->assertSame('@limit int, @label nvarchar(20) OUTPUT', $routines['dbs_proc']->arguments);
        $this->assertSame(DatabaseObjectType::Function, $routines['dbs_double']->kind);
        $this->assertSame('decimal(12,2)', $routines['dbs_double']->returnType);
        $this->assertSame('TABLE', $routines['dbs_rows']->returnType);

        $definition = $this->driver->getRoutineDefinition($this->fixtureDatabase(), 'dbo', DatabaseObjectType::Procedure, $routines['dbs_proc']->specificName);
        $this->assertStringStartsWith('CREATE PROCEDURE dbs_proc', (string) $definition);
        $this->assertStringContainsString('The definition is encrypted.', (string) $this->driver->getRoutineDefinition($this->fixtureDatabase(), 'dbo', DatabaseObjectType::Procedure, $routines['dbs_secret']->specificName));
        $this->assertNull($this->driver->getRoutineDefinition($this->fixtureDatabase(), 'dbo', DatabaseObjectType::Function, $routines['dbs_proc']->specificName), 'The kind must match.');
        $this->assertNull($this->driver->getRoutineDefinition($this->fixtureDatabase(), 'dbo', DatabaseObjectType::Procedure, '1; DROP TABLE x'));

        $triggers = [];

        foreach ($this->driver->getTriggers($this->fixtureDatabase(), 'dbo') as $trigger) {
            $triggers[$trigger->name] = $trigger;
        }

        $this->assertSame('dbs_customers', $triggers['dbs_customers_touch']->table);
        $this->assertSame('AFTER', $triggers['dbs_customers_touch']->timing);
        $this->assertSame(['INSERT', 'UPDATE'], $triggers['dbs_customers_touch']->events);
        $this->assertTrue($triggers['dbs_customers_touch']->enabled);
        $this->assertSame('INSTEAD OF', $triggers['dbs_big_customers_block']->timing);
        $this->assertSame(['DELETE'], $triggers['dbs_big_customers_block']->events);
        $this->assertFalse($triggers['dbs_big_customers_block']->enabled);
        $this->assertStringStartsWith('CREATE TRIGGER dbs_customers_touch', (string) $this->driver->getTriggerDefinition($this->fixtureDatabase(), 'dbo', 'dbs_customers', 'dbs_customers_touch'));
        $this->assertNull($this->driver->getTriggerDefinition($this->fixtureDatabase(), 'dbo', 'dbs_orders', 'dbs_customers_touch'));
    }

    public function test_every_type_reads_back_as_specified_in_the_data_tab(): void
    {
        $this->driver->executeQuery('CREATE TABLE dbs_types (
            id int PRIMARY KEY, b bit, ti tinyint, si smallint, bi bigint, d decimal(12,2), m money, sm smallmoney, f float, r real,
            dt date, t time(3), d2 datetime2(3), dto datetimeoffset(2), dtm datetime, sdt smalldatetime,
            c char(3), vc varchar(10), nc nvarchar(10), tx text, nt ntext, vb varbinary(10), rv rowversion,
            g uniqueidentifier, x xml, geo geography, h hierarchyid, v sql_variant
        )');
        $this->driver->executeQuery("INSERT INTO dbs_types (id, b, ti, si, bi, d, m, sm, f, r, dt, t, d2, dto, dtm, sdt, c, vc, nc, tx, nt, vb, g, x, geo, h, v) VALUES (
            1, 1, 7, -3, 9007199254740993, 1234.5, 2.25, 1.5, 1.5, 0.25,
            '2024-02-29', '13:05:00.5', '2024-02-29 13:05:00.123', '2024-02-29 13:05:00.12 +02:00', '2024-02-29 13:05:00.003', '2024-02-29 13:05',
            'ab', 'caf' + CHAR(233), N'é漢', 'abc', N'é', 0x0102, '6F9619FF-8B86-D011-B42D-00C04FC964FF', N'<a b=\"1\"/>',
            geography::Point(1, 2, 4326), hierarchyid::Parse('/1/'), CAST(42 AS int)
        )");

        $page = $this->driver->getTableData($this->table('dbs_types'), new TableDataRequest(perPage: 10));
        $names = array_map(static fn ($column): string => $column->name, $page->columns);
        $row = array_combine($names, $page->rows[0]);

        $this->assertTrue($row['b']);
        $this->assertSame(7, $row['ti']);
        $this->assertSame(-3, $row['si']);
        $this->assertSame('9007199254740993', $row['bi']);
        $this->assertSame('1234.50', $row['d']);
        $this->assertSame('2.2500', $row['m']);
        $this->assertSame('1.5000', $row['sm']);
        $this->assertSame('1.5', $row['f']);
        $this->assertSame('0.25', $row['r']);
        $this->assertSame('2024-02-29', $row['dt']);
        $this->assertSame('13:05:00.500', $row['t']);
        $this->assertSame('2024-02-29 13:05:00.123', $row['d2']);
        $this->assertSame('2024-02-29 13:05:00.12 +02:00', $row['dto']);
        $this->assertSame('2024-02-29 13:05:00.003', $row['dtm']);
        $this->assertSame('2024-02-29 13:05:00', $row['sdt']);
        $this->assertSame('ab ', $row['c']);
        $this->assertSame('café', $row['vc']);
        $this->assertSame('é漢', $row['nc']);
        $this->assertSame('abc', $row['tx']);
        $this->assertSame('é', $row['nt']);
        $this->assertInstanceOf(BinaryValue::class, $row['vb']);
        $this->assertSame(2, $row['vb']->sizeBytes);
        $this->assertInstanceOf(BinaryValue::class, $row['rv']);
        $this->assertSame(8, $row['rv']->sizeBytes);
        $this->assertSame('6F9619FF-8B86-D011-B42D-00C04FC964FF', $row['g']);
        $this->assertSame('<a b="1"/>', $row['x']);
        $this->assertSame('POINT (2 1)', $row['geo']);
        $this->assertSame('/1/', $row['h']);
        $this->assertSame('42', $row['v']);
    }

    public function test_code_pages_of_collations(): void
    {
        $driver = $this->driver;
        $this->assertInstanceOf(SqlServerDriver::class, $driver);

        $this->assertSame('CP1252', $driver->codePageOf('SQL_Latin1_General_CP1_CI_AS'));
        $this->assertSame('CP932', $driver->codePageOf('Japanese_CI_AS'));
        $this->assertNull($driver->codePageOf('Latin1_General_100_CI_AS_SC_UTF8'), 'UTF-8 collations need no conversion.');
        $this->assertNull($driver->codePageOf('Not_A_Collation'));
    }

    public function test_edits_keep_unicode_text_and_refuse_values_the_server_would_change(): void
    {
        $driver = $this->sqlServer();
        $statement = $driver->rowChangeStatement($this->table('dbs_customers'), RowChange::update(['id' => 1], ['note' => 'é漢字 ✓']));
        $this->assertSame(1, $driver->executeQuery($statement->sql, $statement->bindings)->affectedRows);
        $this->assertSame('é漢字 ✓', $driver->executeQuery('SELECT note FROM dbs_customers WHERE id = 1')->rows[0][0], 'Text is sent as nvarchar.');

        $latin = new DataColumn('code', 'varchar(10)', true, null, false, false, false, false, collation: 'SQL_Latin1_General_CP1_CI_AS');
        $this->assertNull($driver->valueProblem($latin, 'café'));
        $this->assertSame('“漢” cannot be stored in a column with collation SQL_Latin1_General_CP1_CI_AS.', $driver->valueProblem($latin, '漢'));
        $this->assertNull($driver->valueProblem(new DataColumn('note', 'nvarchar(max)', true, null, false, false, false, false, collation: 'SQL_Latin1_General_CP1_CI_AS'), '漢'));
        $this->assertSame('“2024-02-29 13:05:00.001” would be rounded by a datetime column.', $driver->valueProblem(new DataColumn('at', 'datetime', true, null, false, false, false, false), '2024-02-29 13:05:00.001'));
    }

    public function test_columns_the_server_writes_itself_are_read_only(): void
    {
        $driver = $this->sqlServer();

        $this->assertSame('identity', $driver->columnReadOnlyReason('int', true));
        $this->assertSame('rowversion', $driver->columnReadOnlyReason('timestamp', false));
        $this->assertSame('xml', $driver->columnReadOnlyReason('xml', false));
        $this->assertSame('shown as text', $driver->columnReadOnlyReason('geography', false));
        $this->assertSame('shown as text', $driver->columnReadOnlyReason('sql_variant', false));
        $this->assertSame('binary', $driver->columnReadOnlyReason('image', false));
        $this->assertNull($driver->columnReadOnlyReason('nvarchar(50)', false));
        $this->assertNull($driver->columnReadOnlyReason('datetime2(3)', false));
    }

    public function test_a_failed_edit_rolls_back_the_whole_apply(): void
    {
        $driver = $this->sqlServer();
        $driver->beginTransaction();
        $first = $driver->rowChangeStatement($this->table('dbs_orders'), RowChange::update(['id' => 1], ['total' => '99.00']));
        $driver->executeQuery($first->sql, $first->bindings);

        try {
            // The batch aborts inside the open transaction (XACT_ABORT is off: it stays open).
            $driver->executeQuery('UPDATE dbs_orders SET total = CAST(? AS int) WHERE id = 1', ['not a number']);
            $this->fail('Expected a conversion error.');
        } catch (QueryExecutionException) {
            $driver->rollBackTransaction();
        }

        $this->assertFalse($driver->inTransaction());
        $this->assertSame('10.50', $driver->executeQuery('SELECT total FROM dbs_orders WHERE id = 1')->rows[0][0]);

        // A doomed transaction (XACT_STATE() = -1) is rolled back by the server at the end of
        // the batch, which reports it as an error; nothing of the Apply stays.
        $driver->beginTransaction();
        $driver->executeQuery($first->sql, $first->bindings);

        try {
            $driver->executeQuery("SET XACT_ABORT ON; BEGIN TRY SELECT CAST(N'x' AS int); END TRY BEGIN CATCH END CATCH;");
            $this->fail('Expected the doomed transaction to be reported.');
        } catch (QueryExecutionException $exception) {
            $this->assertSame('3998', $exception->engineCode);
            $driver->rollBackTransaction();
        } finally {
            $driver->executeQuery('SET XACT_ABORT OFF');
        }

        $this->assertFalse($driver->inTransaction());
        $this->assertSame('10.50', $driver->executeQuery('SELECT total FROM dbs_orders WHERE id = 1')->rows[0][0]);
    }

    private function sqlServer(): SqlServerDriver
    {
        $this->assertInstanceOf(SqlServerDriver::class, $this->driver);

        return $this->driver;
    }

    /**
     * The base test asks for RESTRICT, which SQL Server does not have (NO ACTION refuses the same deletes).
     */
    public function test_add_and_drop_index_and_foreign_key(): void
    {
        $this->changeTable('dbs_orders', function (array $d): array {
            $d['foreignKeys'] = [];
            $d['indexes'][] = ['name' => 'dbs_orders_pair_idx', 'originalName' => null, 'columns' => ['customer_id', 'total'], 'kind' => 'unique'];

            return $d;
        });

        $after = $this->definition('dbs_orders');
        $this->assertSame([], $after->foreignKeys);
        $pair = array_values(array_filter($after->indexes, static fn ($i) => $i->columns === ['customer_id', 'total']));
        $this->assertCount(1, $pair);
        $this->assertTrue($pair[0]->unique());

        $this->changeTable('dbs_orders', function (array $d): array {
            $d['indexes'] = array_values(array_filter($d['indexes'], static fn (array $i): bool => $i['columns'] !== ['customer_id', 'total']));
            $d['foreignKeys'][] = [
                'name' => 'dbs_orders_customer_fk2', 'originalName' => null, 'columns' => ['customer_id'],
                'referencedSchema' => 'dbo', 'referencedTable' => 'dbs_customers', 'referencedColumns' => ['id'],
                'onUpdate' => null, 'onDelete' => 'NO ACTION',
            ];

            return $d;
        });

        $after = $this->definition('dbs_orders');
        $this->assertCount(1, $after->foreignKeys);
        $this->assertSame('NO ACTION', $after->foreignKeys[0]->onDelete);
        $this->assertSame(1, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM dbs_orders')));
    }

    public function test_retyping_a_column_with_a_unique_key_and_a_default_keeps_both(): void
    {
        $this->driver->executeQuery("ALTER TABLE dbs_customers ADD code varchar(10) NOT NULL CONSTRAINT DF__dbs_custo__code__3A81B327 DEFAULT 'none' WITH VALUES");
        $this->driver->executeQuery("UPDATE dbs_customers SET code = CONCAT('c', id)");
        $this->driver->executeQuery('ALTER TABLE dbs_customers ADD CONSTRAINT dbs_customers_code_uq UNIQUE (code)');
        $this->driver->executeQuery("EXEC sp_addextendedproperty N'MS_Description', N'Old', N'SCHEMA', N'dbo', N'TABLE', N'dbs_customers', N'COLUMN', N'code'");

        $plan = $this->changeTable('dbs_customers', function (array $d): array {
            $code = self::columnIndex($d, 'code');
            $d['columns'][$code]['type'] = 'nvarchar(20)';
            $d['columns'][$code]['comment'] = 'Customer code';
            $d['options']['comment'] = 'Customers';

            return $d;
        });

        $this->assertContains('ALTER TABLE [dbo].[dbs_customers] DROP CONSTRAINT [DF__dbs_custo__code__3A81B327]', $plan->statements);
        $after = $this->definition('dbs_customers');
        $code = $after->column('code');
        $this->assertSame('nvarchar(20)', $code?->type);
        $this->assertSame('none', $code->default->value);
        $this->assertSame('Customer code', $code->comment);
        $this->assertSame('Customers', $after->options->comment);
        $this->assertCount(1, array_filter($after->indexes, static fn ($i) => $i->columns === ['code'] && $i->unique() && $i->constraint));
        $this->assertSame([['c1'], ['c2'], ['c3']], $this->driver->executeQuery('SELECT code FROM dbs_customers ORDER BY id')->rows);
        $this->assertTrue($this->schemaEditor()->planTableChange($after, $after)->isEmpty(), 'What was saved reads back unchanged.');
    }

    public function test_the_identity_of_an_existing_column_is_refused(): void
    {
        $current = $this->definition('dbs_orders');
        $data = $current->toArray();
        $data['columns'][self::columnIndex($data, 'customer_id')]['autoIncrement'] = true;

        $this->expectException(SchemaChangeRejectedException::class);
        $this->expectExceptionMessage('SQL Server cannot change the identity of an existing column.');
        $this->schemaEditor()->planTableChange($current, TableDefinition::fromArray($data, $current->table));
    }

    /**
     * T-SQL takes at most 1,000 rows in one VALUES list.
     */
    protected function createNumbers(int $count): void
    {
        $this->driver->executeQuery('CREATE TABLE dbs_numbers (n int NOT NULL PRIMARY KEY, half int NOT NULL, label varchar(250) NOT NULL)');

        foreach (array_chunk(range(1, $count), 1000) as $chunk) {
            $this->driver->executeQuery('INSERT INTO dbs_numbers (n, half, label) VALUES '.implode(', ', array_map(
                static fn (int $n): string => sprintf("(%d, %d, 'row %d %s')", $n, intdiv($n, 2), $n, str_repeat('x', 200)),
                $chunk,
            )));
        }
    }

    protected function restoreDatabaseName(): string
    {
        return $this->fixtureDatabase().'_r';
    }

    protected function emptyDatabase(): DatabaseDriverInterface
    {
        $name = $this->restoreDatabaseName();
        $this->admin('master')->exec(sprintf('CREATE DATABASE [%s]', $name));
        $driver = $this->makeDriver();
        $driver->connect($this->config(['database' => $name]));

        return $driver;
    }

    protected function createTypesTable(): void
    {
        $this->driver->executeQuery("CREATE TABLE dbs_types (
            id int IDENTITY(1,1) NOT NULL CONSTRAINT dbs_types_pk PRIMARY KEY,
            label nvarchar(100) NULL CONSTRAINT dbs_types_label_df DEFAULT N'it''s',
            [Odd \"name]]] decimal(20,0) NULL CONSTRAINT dbs_types_positive CHECK ([Odd \"name]]] > -2),
            price decimal(20,5) NULL, ratio float NULL, small real NULL,
            flag bit NOT NULL CONSTRAINT dbs_types_flag_df DEFAULT 1,
            day date NULL, moment datetime2(3) NULL, stamp datetimeoffset NULL, clock time NULL,
            old datetime NULL, coarse smalldatetime NULL, cash money NULL,
            body nvarchar(max) COLLATE Latin1_General_BIN2 NULL, latin varchar(50) COLLATE Latin1_General_CI_AS NULL,
            raw varbinary(max) NULL, uid uniqueidentifier NULL, doc xml NULL, place geography NULL, node hierarchyid NULL,
            doubled AS (price * 2) PERSISTED,
            CONSTRAINT dbs_types_label UNIQUE (label, price)
        )");
        $this->driver->executeQuery('CREATE INDEX dbs_types_flagged ON dbs_types (label DESC) INCLUDE (price) WHERE flag = 1');
        $this->driver->executeQuery("EXEC sys.sp_addextendedproperty @name = N'MS_Description', @value = N'the types', @level0type = N'SCHEMA', @level0name = N'dbo', @level1type = N'TABLE', @level1name = N'dbs_types'");
        $this->driver->executeQuery("EXEC sys.sp_addextendedproperty @name = N'MS_Description', @value = N'semi; colon''s', @level0type = N'SCHEMA', @level0name = N'dbo', @level1type = N'TABLE', @level1name = N'dbs_types', @level2type = N'COLUMN', @level2name = N'label'");
        $this->driver->executeQuery(
            "SET IDENTITY_INSERT dbs_types ON;
             INSERT INTO dbs_types (id, label, [Odd \"name]]], price, ratio, small, flag, day, moment, stamp, clock, old, coarse, cash, body, latin, raw, uid, doc, place, node) VALUES
             (1, N'', 12345678901234567890, 12345678901234.56789, 0.1, 16777216, 0, '2024-02-29', '2024-02-29 23:59:59.123', '2024-03-31 01:30:00 +02:00', '23:59:59.5',
              '2024-02-29T23:59:59.997', '2024-02-29T23:59:00', 12.3456, ?, 'café', 0x00FF27, 'A0EEBC99-9C0B-4EF8-BB6D-6BB9BD380A11', N'<a b=\"c\">x &amp; y</a>',
              geography::Point(47.65, -122.34, 4326), hierarchyid::Parse('/1/2/')),
             (2, NULL, NULL, -0.00001, -1.5E+300, 0, 1, NULL, NULL, NULL, NULL, NULL, NULL, NULL, N'', NULL, 0x, NULL, NULL, NULL, NULL);
             SET IDENTITY_INSERT dbs_types OFF",
            ["quote ' double \" back\\slash \\n \r\n\ttab ; -- /* 😀 日本 ? :x\nGO\nGO 2\n"],
        );
        $this->driver->executeQuery("DBCC CHECKIDENT (N'dbs_types', RESEED, 7) WITH NO_INFOMSGS");
    }

    protected function createTrigger(): void
    {
        $this->driver->executeQuery('CREATE TRIGGER dbo.dbs_touch ON dbo.dbs_customers AFTER UPDATE AS SET NOCOUNT ON');
    }

    public function test_export_binary_is_whole(): void
    {
        $bytes = random_bytes(100000);
        $this->driver->executeQuery('CREATE TABLE dbs_files (id int PRIMARY KEY, body varbinary(max))');
        $this->driver->executeQuery('INSERT INTO dbs_files VALUES (1, 0x'.bin2hex($bytes).'), (2, 0x'.bin2hex('plain text').'), (3, NULL)');

        $exporter = $this->exporter();
        $exporter->beginExport(30);
        $rows = $this->rowsOf($exporter->streamTable($this->table('dbs_files'), new TableDataRequest(orderBy: [new SortClause('id', SortDirection::Ascending)])));
        $this->assertEquals([new RawBytes($bytes), new RawBytes('plain text'), null], array_column($rows, 1));
        $exporter->endExport();
    }

    public function test_export_values_are_exact(): void
    {
        $this->driver->executeQuery('CREATE TABLE dbs_exact (a varchar(20), b varchar(20), big decimal(20,0), dec_value decimal(30,5), dbl float, zeros varchar(20), flag bit)');
        $this->driver->executeQuery("INSERT INTO dbs_exact VALUES (NULL, '', 18446744073709551615, '12345678901234.56789', 0.1, '00012', 1)");

        $exporter = $this->exporter();
        $exporter->beginExport(30);
        $stream = $exporter->streamTable($this->table('dbs_exact'), new TableDataRequest);
        [$row] = $this->rowsOf($stream);
        $this->assertSame([null, '', '18446744073709551615', '12345678901234.56789'], array_slice($row, 0, 4));
        $this->assertSame(0.1, (float) $this->scalar($row[4]));
        $this->assertSame(['00012', '1'], array_slice($row, 5));
        $this->assertSame([false, false, true, true, true, false, true], array_map(static fn ($column): bool => $column->numeric, $stream->columns));
        $this->assertSame("N'00012'", $exporter->exportLiteral('00012', $stream->columns[5]));
        $this->assertSame('18446744073709551615', $exporter->exportLiteral('18446744073709551615', $stream->columns[2]));
        $exporter->endExport();
    }

    public function test_export_sees_one_moment(): void
    {
        $this->admin('master')->exec(sprintf('ALTER DATABASE [%s] SET ALLOW_SNAPSHOT_ISOLATION ON', $this->fixtureDatabase()));
        $other = $this->makeDriver();
        $other->connect($this->config());
        $exporter = $this->exporter();
        $exporter->beginExport(30);
        $this->assertSame([], $exporter->exportWarnings());
        $other->executeQuery("INSERT INTO dbs_customers (name, email) VALUES ('Late', 'late@example.test')");
        $other->disconnect();

        $this->assertCount(3, $this->rowsOf($exporter->streamTable($this->table('dbs_customers'), new TableDataRequest)));
        $exporter->endExport();
        $this->assertSame(4, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM dbs_customers')));
        $this->assertSame(0, $this->firstInt($this->driver->executeQuery('SELECT @@TRANCOUNT')), 'The snapshot transaction is closed.');
    }

    public function test_without_snapshot_isolation_the_export_says_it_reads_committed_rows(): void
    {
        $exporter = $this->exporter();
        $exporter->beginExport(30);

        $this->assertSame([sprintf(
            'The database "%s" does not allow snapshot isolation, so the export read each table as it was when it was read: tables changed during the export may not match each other.',
            $this->fixtureDatabase(),
        )], $exporter->exportWarnings());
        $this->assertCount(3, $this->rowsOf($exporter->streamTable($this->table('dbs_customers'), new TableDataRequest)));
        $exporter->endExport();
    }

    #[TestWith(['SELECT 1'])]
    public function test_query_export_cannot_write(string $sql): void
    {
        $this->assertQueryExportRefused($sql);
    }

    public function test_query_export_rejects_statement_without_rows(): void
    {
        $this->assertQueryExportRefused('SET NOCOUNT ON');
    }

    public function test_query_export_streams_every_row(): void
    {
        $this->assertQueryExportRefused('SELECT id FROM dbs_customers');
    }

    private function assertQueryExportRefused(string $sql): void
    {
        $exporter = $this->exporter();
        $exporter->beginExport(30);

        try {
            $exporter->streamQuery($sql);
            $this->fail('Expected the query export to be refused.');
        } catch (ExportFailedException $exception) {
            $this->assertSame('query_export_unsupported', $exception->errorCode);
        } finally {
            $exporter->endExport();
        }
    }

    public function test_sql_files_are_go_batches_that_keep_identity_values(): void
    {
        [$sql] = $this->sqlExport(['dbs_customers', 'dbs_orders']);

        $this->assertMatchesRegularExpression('/\[id\] int IDENTITY\(1, 1\) NOT NULL/', $sql);
        $this->assertStringContainsString("SET IDENTITY_INSERT [dbo].[dbs_customers] ON;\nGO\nINSERT INTO [dbo].[dbs_customers] ([id], ", $sql);
        $this->assertStringContainsString(";\nGO\nSET IDENTITY_INSERT [dbo].[dbs_customers] OFF;\nGO\n", $sql);
        $this->assertGreaterThan(strpos($sql, 'INSERT INTO [dbo].[dbs_orders]'), strpos($sql, 'FOREIGN KEY'), 'Foreign keys come after the rows.');
        $this->assertSame(0, preg_match('/;\n(?!GO\n)/', $sql), 'Every statement is its own batch.');
    }

    public function test_import_batches_stay_under_the_parameter_limit(): void
    {
        $this->driver->executeQuery('CREATE TABLE dbs_wide (c1 int NOT NULL PRIMARY KEY, c2 int, c3 int, c4 int, c5 int, c6 int, c7 nvarchar(20))');
        $table = $this->importer()->importTable($this->table('dbs_wide'));
        $this->assertNotNull($table);
        $importer = $this->beginImportOf($table, ['c1', 'c2', 'c3', 'c4', 'c5', 'c6', 'c7']);
        $this->assertSame(285, $importer->maxBatchRows(), 'At most 2,000 values in one statement.');

        $result = $importer->insertRows(array_map(static fn (int $n): array => [$n, $n, $n, $n, $n, $n, 'row '.$n], range(1, 285)));
        $importer->commitImport();
        $importer->endImport();
        $this->assertEquals(new ImportBatchResult(285, 0, 0), $result);
        $this->assertSame(285, $this->importedCount('dbs_wide'));

        $narrow = $this->beginImportOf($table, ['c1']);
        $this->assertSame(500, $narrow->maxBatchRows());
        $narrow->endImport();
    }

    public function test_a_mapped_identity_column_is_written_and_then_switched_off(): void
    {
        $table = $this->importer()->importTable($this->table('dbs_customers'));
        $this->assertNotNull($table);
        $importer = $this->beginImportOf($table, ['id', 'name', 'email']);
        $importer->insertRows([[10, 'Ten', 'ten@example.test'], [11, 'Eleven', 'eleven@example.test']]);
        $importer->commitImport();
        $importer->endImport();

        $this->driver->executeQuery("INSERT INTO dbs_customers (name, email) VALUES ('Next', 'next@example.test')");
        $this->assertSame(12, $this->firstInt($this->driver->executeQuery("SELECT id FROM dbs_customers WHERE name = 'Next'")));

        try {
            $this->driver->executeQuery("INSERT INTO dbs_customers (id, name, email) VALUES (20, 'Twenty', 'twenty@example.test')");
            $this->fail('IDENTITY_INSERT must be off after the import.');
        } catch (QueryExecutionException $exception) {
            $this->assertStringContainsString('IDENTITY_INSERT', $exception->getMessage());
        }

        // Without the identity column nothing is switched on.
        $importer = $this->beginImportOf($table, ['name', 'email']);
        $importer->insertRows([['Auto', 'auto@example.test']]);
        $importer->commitImport();
        $importer->endImport();
        $this->assertSame(13, $this->firstInt($this->driver->executeQuery("SELECT id FROM dbs_customers WHERE name = 'Auto'")));
    }

    public function test_keep_and_update_take_the_default_of_a_missing_value(): void
    {
        $table = $this->createImportTable();
        $this->driver->executeQuery("INSERT INTO dbs_imp (id, code, status) VALUES (1, 'a', 'old')");

        $importer = $this->beginImportOf($table, ['id', 'code', 'status'], DuplicateAction::Update, ['id']);
        $this->assertEquals(new ImportBatchResult(2, 1, 0), $importer->insertRows([[1, 'a', 'kept'], [2, 'b', MissingValue::Value], [3, 'c', 'given']]));
        $importer->commitImport();
        $importer->endImport();

        $this->assertSame([['1', 'kept'], ['2', 'new'], ['3', 'given']], $this->driver->executeQuery('SELECT CAST(id AS varchar(5)), status FROM dbs_imp ORDER BY id')->rows);
    }

    public function test_a_doomed_transaction_fails_the_import_and_keeps_nothing(): void
    {
        $table = $this->createImportTable();
        $this->driver->executeQuery("CREATE TRIGGER dbs_imp_doom ON dbs_imp AFTER INSERT AS
            BEGIN
                SET XACT_ABORT ON;
                IF EXISTS (SELECT 1 FROM inserted WHERE code = 'doom') THROW 50001, 'doomed by the trigger', 1;
            END");
        $importer = $this->beginImportOf($table, ['id', 'code']);
        $importer->insertRows([[1, 'ok']]);

        try {
            $importer->insertRows([[2, 'doom']]);
            $this->fail('Expected the import to fail.');
        } catch (DatabaseDriverException $exception) {
            $this->assertNotInstanceOf(RowRejectedException::class, $exception, 'Not a bad row: the whole transaction is gone.');
            $this->assertStringContainsString('doomed by the trigger', $exception->getMessage());
            $this->assertStringContainsString('rolled back', $exception->getMessage());
        } finally {
            $importer->endImport();
        }

        $this->assertFalse($this->driver->inTransaction());
        $this->assertSame(0, $this->importedCount('dbs_imp'));
    }

    public function test_sql_files_are_read_as_go_batches(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'dbs_sql_');
        file_put_contents($path, "CREATE TABLE dbs_file (id int PRIMARY KEY, note nvarchar(100));\nINSERT INTO dbs_file VALUES (1, N'one; GO');\nGO\n"
            ."CREATE PROCEDURE dbs_file_count AS\nBEGIN\n    SELECT COUNT(*) FROM dbs_file;\nEND\nGO\n"
            ."INSERT INTO dbs_file VALUES (2, N'line\nGO\nstill text')\ngo 1\n");

        try {
            $batches = iterator_to_array((new SqlFileReader($path, SqlDialect::for(DatabaseType::SQLServer)))->statements(), false);
        } finally {
            @unlink($path);
        }

        $this->assertCount(3, $batches);

        foreach ($batches as $batch) {
            $this->driver->executeQuery($batch->sql);
        }

        $this->assertSame([[1, 'one; GO'], [2, "line\nGO\nstill text"]], $this->driver->executeQuery('SELECT id, note FROM dbs_file ORDER BY id')->rows);
        $this->assertSame(2, $this->firstInt($this->driver->executeQuery('EXEC dbs_file_count')));
    }

    protected function objectFixtures(): array
    {
        $this->driver->executeQuery('CREATE FUNCTION dbo.dbs_fn (@a int) RETURNS int AS BEGIN RETURN @a + 1; END');
        $this->driver->executeQuery('CREATE PROCEDURE dbo.dbs_proc @a int AS BEGIN SET NOCOUNT ON; SELECT @a AS a; END');
        $this->driver->executeQuery('CREATE FUNCTION dbo.dbs_tvf (@min int) RETURNS TABLE AS RETURN (SELECT id, name FROM dbo.dbs_customers WHERE id >= @min)');
        $this->driver->executeQuery("CREATE TRIGGER dbo.dbs_trg ON dbo.dbs_customers AFTER INSERT AS BEGIN SET NOCOUNT ON; UPDATE c SET note = N'from trigger' FROM dbo.dbs_customers c JOIN inserted i ON i.id = c.id; END");

        return [
            $this->objectRef(DatabaseObjectType::View, 'dbs_big_customers'),
            $this->routine(DatabaseObjectType::Function, 'dbs_fn'),
            $this->routine(DatabaseObjectType::Procedure, 'dbs_proc'),
            $this->routine(DatabaseObjectType::Function, 'dbs_tvf'),
            $this->objectRef(DatabaseObjectType::Trigger, 'dbs_trg', 'dbs_customers'),
        ];
    }

    protected function routineFixtures(): array
    {
        $this->driver->executeQuery('CREATE FUNCTION dbo.dbs_add (@a int, @b int) RETURNS int AS BEGIN RETURN @a + @b; END');
        $this->driver->executeQuery('CREATE FUNCTION dbo.dbs_echo (@s nvarchar(max)) RETURNS nvarchar(max) AS BEGIN RETURN @s; END');
        $this->driver->executeQuery("CREATE PROCEDURE dbo.dbs_report @p_min int, @p_count int OUTPUT, @p_tag nvarchar(20) OUTPUT AS
            BEGIN
                SET NOCOUNT ON;
                SELECT id FROM dbo.dbs_customers WHERE id >= @p_min ORDER BY id;
                SELECT @p_count = COUNT(*) FROM dbo.dbs_customers WHERE id >= @p_min;
                SET @p_tag = @p_tag + N'!';
                SELECT N'second' AS label;
            END");

        return [
            'add' => $this->routine(DatabaseObjectType::Function, 'dbs_add'),
            'echo' => $this->routine(DatabaseObjectType::Function, 'dbs_echo'),
            'report' => $this->routine(DatabaseObjectType::Procedure, 'dbs_report'),
        ];
    }

    private function routine(DatabaseObjectType $kind, string $name): ObjectReference
    {
        $matches = array_values(array_filter(
            $this->driver->getRoutines($this->fixtureDatabase(), 'dbo'),
            static fn (RoutineInfo $routine): bool => $routine->name === $name && $routine->kind === $kind,
        ));
        $this->assertCount(1, $matches, $name);

        return $this->objectRef($kind, $name, lookupName: $matches[0]->specificName);
    }

    /**
     * OUTPUT parameters of T-SQL also take a value: INOUT.
     */
    public function test_parameters_are_read_in_order(): void
    {
        $parameters = $this->objectEditor()->routineParameters($this->routineFixtures()['report']);

        $this->assertSame(
            [[1, 'p_min', 'IN', 'int'], [2, 'p_count', 'INOUT', 'int'], [3, 'p_tag', 'INOUT', 'nvarchar(20)']],
            array_map(static fn (RoutineParameter $p): array => [$p->position, $p->name, $p->mode, $p->type], $parameters),
        );
    }

    public function test_procedure_returns_result_sets_and_out_values(): void
    {
        $report = $this->routineFixtures()['report'];
        $result = $this->objectEditor()->runRoutine($report, ['2', null, 'x'], new QueryOptions(maxRows: 100, timeoutSeconds: 30), 20, 100);

        $this->assertSame(['p_count' => '2', 'p_tag' => 'x!'], $result->outValues);
        $this->assertCount(2, $result->resultSets);
        $this->assertSame([[2], [3]], $result->resultSets[0]->rows);
        $this->assertSame([['second']], $result->resultSets[1]->rows);
        $this->assertFalse($result->resultSetsOmitted);

        $limited = $this->objectEditor()->runRoutine($report, ['2', null, 'x'], new QueryOptions(maxRows: 100, timeoutSeconds: 30), 1, 100);
        $this->assertCount(1, $limited->resultSets);
        $this->assertTrue($limited->resultSetsOmitted);
        $this->assertSame(['p_count' => '2', 'p_tag' => 'x!'], $limited->outValues, 'OUTPUT values are read even when result sets are cut.');
    }

    /**
     * A trigger without SET NOCOUNT ON sends its own row counts with the statement's:
     * only the statement's count tells whether the key matched one row.
     */
    public function test_a_row_change_counts_its_own_rows_when_a_trigger_writes_more(): void
    {
        $this->driver->executeQuery('CREATE TABLE dbo.dbs_audited (id int PRIMARY KEY, v int NULL)');
        $this->driver->executeQuery('CREATE TABLE dbo.dbs_audit_log (id int NULL)');
        $this->driver->executeQuery('INSERT INTO dbo.dbs_audited (id, v) VALUES (1, 1), (2, 2)');
        $this->driver->executeQuery('CREATE TRIGGER dbo.dbs_audit ON dbo.dbs_audited AFTER UPDATE, DELETE AS
            BEGIN
                INSERT INTO dbo.dbs_audit_log (id) SELECT id FROM deleted;
                INSERT INTO dbo.dbs_audit_log (id) VALUES (7), (8), (9);
            END');
        $editor = $this->driver;
        $this->assertInstanceOf(RecordEditorInterface::class, $editor);

        foreach ([RowChange::update(['id' => 1], ['v' => 10]), RowChange::delete(['id' => 2])] as $change) {
            $statement = $editor->rowChangeStatement($this->table('dbs_audited'), $change);
            $this->assertSame(1, $statement->affectedRows($this->driver->executeQuery($statement->sql, $statement->bindings)), $change->type->value);
        }
    }

    /**
     * A login whose language reads dates as day-month-year (British, German, French…)
     * reads "2024-02-03 10:00:00" as 2 March for datetime: keys and values the data tab
     * sends must mean the same date for every login.
     */
    public function test_datetime_keys_and_values_do_not_depend_on_the_login_language(): void
    {
        $this->driver->executeQuery('CREATE TABLE dbo.dbs_when (at datetime NOT NULL PRIMARY KEY, sm smalldatetime NULL, note nvarchar(10) NULL)');
        $this->driver->executeQuery("INSERT INTO dbo.dbs_when (at, note) VALUES ('2024-02-03T10:00:00.003', N'feb'), ('2024-03-02T10:00:00', N'mar')");
        $this->driver->executeQuery('SET LANGUAGE British');
        $editor = $this->driver;
        $this->assertInstanceOf(RecordEditorInterface::class, $editor);
        $table = $this->table('dbs_when');

        try {
            foreach ([
                RowChange::update(['at' => '2024-02-03 10:00:00.003'], ['note' => 'x']),
                RowChange::update(['at' => '2024-02-03 10:00:00.003'], ['at' => '2024-02-29 08:00:00.997', 'sm' => '2024-02-29 08:00:00']),
            ] as $change) {
                $statement = $editor->rowChangeStatement($table, $change);
                $this->assertSame(1, $statement->affectedRows($this->driver->executeQuery($statement->sql, $statement->bindings)));
            }

            $this->assertSame(1, $editor->countRowsWithKey($table, ['at' => '2024-02-29 08:00:00.997'], new QueryOptions(maxRows: 1, timeoutSeconds: 10)));
            $this->assertSame(
                [['2024-02-29T08:00:00.997', '2024-02-29T08:00:00', 'x'], ['2024-03-02T10:00:00', null, 'mar']],
                $this->driver->executeQuery('SELECT CONVERT(varchar(23), at, 126), CONVERT(varchar(19), sm, 126), note FROM dbo.dbs_when ORDER BY at')->rows,
            );
        } finally {
            $this->driver->executeQuery('SET LANGUAGE us_english');
        }
    }

    /**
     * Selected rows are exported by key: datetime keys mean the same date for every login.
     */
    public function test_rows_are_exported_by_datetime_key_under_any_login_language(): void
    {
        $this->driver->executeQuery('CREATE TABLE dbo.dbs_when (at datetime NOT NULL PRIMARY KEY, note nvarchar(10) NULL)');
        $this->driver->executeQuery("INSERT INTO dbo.dbs_when (at, note) VALUES ('2024-02-03T10:00:00.003', N'feb'), ('2024-03-02T10:00:00', N'mar'), ('2024-02-29T00:00:00', N'leap')");
        $this->driver->executeQuery('SET LANGUAGE British');

        try {
            $exporter = $this->exporter();
            $exporter->beginExport(30);
            $rows = $this->rowsOf($exporter->streamTable(
                $this->table('dbs_when'),
                new TableDataRequest(orderBy: [new SortClause('at', SortDirection::Ascending)], columns: ['note']),
                [['at' => '2024-02-03 10:00:00.003'], ['at' => '2024-02-29 00:00:00.000']],
            ));
            $exporter->endExport();
            $this->assertSame([['feb'], ['leap']], $rows);
        } finally {
            $this->driver->executeQuery('SET LANGUAGE us_english');
        }
    }

    /**
     * A result set followed by a narrower one (fewer columns): reading the second must not
     * look for the first one's columns. Found in the browser: a procedure's SELECT * and
     * then the OUTPUT values failed with "Invalid column index".
     */
    public function test_a_narrower_result_set_after_a_wider_one_is_read(): void
    {
        $batch = $this->driver->executeQuery("SELECT 1 AS a, N'x' AS b, 0x00FF AS c; SELECT 2 AS d");
        $this->assertEquals([[1, 'x', BinaryValue::fromBytes("\x00\xFF")]], $batch->rows);
        $this->assertSame([[2]], $batch->moreResults[0]->rows ?? null);

        $this->routineFixtures();
        $this->driver->executeQuery("CREATE PROCEDURE dbo.dbs_counted @p_min int, @p_count int OUTPUT AS
            BEGIN
                SELECT id, id * 10 AS tens, N'row' AS label FROM dbo.dbs_customers WHERE id >= @p_min ORDER BY id;
                SELECT @p_count = COUNT(*) FROM dbo.dbs_customers;
            END");

        $result = $this->objectEditor()->runRoutine($this->routine(DatabaseObjectType::Procedure, 'dbs_counted'), ['2', null], new QueryOptions(maxRows: 100, timeoutSeconds: 30), 20, 100);

        $this->assertSame([[2, 20, 'row'], [3, 30, 'row']], $result->resultSets[0]->rows ?? null);
        $this->assertCount(1, $result->resultSets);
        $this->assertSame(['p_count' => '3'], $result->outValues);
    }

    public function test_table_valued_functions_return_rows_and_read_only_users_cannot_run_routines(): void
    {
        $this->objectFixtures();
        $tvf = $this->routine(DatabaseObjectType::Function, 'dbs_tvf');

        $result = $this->objectEditor()->runRoutine($tvf, ['2'], new QueryOptions(maxRows: 100, timeoutSeconds: 30), 20, 100);
        $this->assertSame([[2, 'Grace'], [3, 'Edsger']], $result->resultSets[0]->rows);

        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage(self::READ_ONLY_REFUSAL);
        $this->objectEditor()->runRoutine($tvf, ['2'], new QueryOptions(maxRows: 100, timeoutSeconds: 30, readOnly: true), 20, 100);
    }

    public function test_edited_objects_keep_their_text_and_disabled_triggers_stay_disabled(): void
    {
        $this->objectFixtures();
        $editor = $this->objectEditor();
        $options = new QueryOptions(timeoutSeconds: 30);
        $proc = $this->routine(DatabaseObjectType::Procedure, 'dbs_proc');

        $saved = $this->saveObject($proc, 'CREATE PROCEDURE dbo.dbs_proc @a int AS BEGIN SET NOCOUNT ON; SELECT @a * 2 AS a; END');
        $this->assertTrue($saved->succeeded, (string) $saved->message);
        $this->assertSame('CREATE PROCEDURE dbo.dbs_proc @a int AS BEGIN SET NOCOUNT ON; SELECT @a * 2 AS a; END', $editor->readObjectDefinition($proc));
        $this->assertSame([[8]], $editor->runRoutine($proc, ['4'], $options, 20, 10)->resultSets[0]->rows);
        $this->assertSame($proc->lookupName, $saved->routineId, 'Altered in place: the same object.');

        $trigger = $this->objectRef(DatabaseObjectType::Trigger, 'dbs_trg', 'dbs_customers');
        $this->assertTrue($this->schemaEditor()->applySchemaPlan($editor->planObjectAction($trigger, ObjectAction::Disable, null), $options)->succeeded);
        $this->assertNull($this->insertedNote('t1'));

        $edited = $this->saveObject($trigger, "CREATE TRIGGER dbo.dbs_trg ON dbo.dbs_customers AFTER INSERT AS BEGIN SET NOCOUNT ON; UPDATE c SET note = N'edited' FROM dbo.dbs_customers c JOIN inserted i ON i.id = c.id; END");
        $this->assertTrue($edited->succeeded, (string) $edited->message);
        $this->assertNull($this->insertedNote('t2'), 'Still disabled after the edit.');

        $this->assertTrue($this->schemaEditor()->applySchemaPlan($editor->planObjectAction($trigger, ObjectAction::Enable, null), $options)->succeeded);
        $this->assertSame('edited', $this->insertedNote('t3'));

        $this->expectException(SchemaChangeRejectedException::class);
        $editor->planObjectAction($proc, ObjectAction::Rename, 'dbs_proc2');
    }

    public function test_maintenance_plans_update_statistics_and_rebuild_indexes(): void
    {
        $editor = $this->objectEditor();

        $this->assertSame(['UPDATE STATISTICS [dbo].[dbs_customers]'], $editor->planMaintenance($this->table('dbs_customers'), MaintenanceAction::Analyze)->statements);
        $this->assertSame(['ALTER INDEX ALL ON [dbo].[dbs_customers] REBUILD'], $editor->planMaintenance($this->table('dbs_customers'), MaintenanceAction::Optimize)->statements);
    }

    private function insertedNote(string $tag): ?string
    {
        $email = $tag.'@example.test';
        $this->driver->executeQuery('INSERT INTO dbs_customers (name, email) VALUES (?, ?)', [$tag, $email]);
        $note = $this->driver->executeQuery('SELECT note FROM dbs_customers WHERE email = ?', [$email])->rows[0][0] ?? null;

        return is_string($note) ? $note : null;
    }

    public function test_messages_have_no_driver_prefix(): void
    {
        try {
            $this->driver->executeQuery('SELECT 1/0');
            $this->fail('Expected an error.');
        } catch (QueryExecutionException $exception) {
            $this->assertSame('Divide by zero error encountered.', $exception->getMessage());
            $this->assertSame('8134', $exception->engineCode);
        }
    }

    public function test_old_servers_are_refused(): void
    {
        SqlServerDriver::ensureVersion('16.0.1000.6');
        SqlServerDriver::ensureVersion('13.0.4001.0');

        $this->expectException(ConnectionFailedException::class);
        $this->expectExceptionMessage('SQL Server 2016 SP1');
        SqlServerDriver::ensureVersion('12.0.6024.0');
    }

    public function test_wrong_password_message_names_the_login_problem(): void
    {
        try {
            $this->makeDriver()->connect($this->config(['password' => 'wrong-'.bin2hex(random_bytes(4))]));
            $this->fail('Expected authentication to fail.');
        } catch (AuthenticationFailedException $exception) {
            $this->assertStringStartsWith('Login failed', $exception->getMessage());
        }
    }
}
