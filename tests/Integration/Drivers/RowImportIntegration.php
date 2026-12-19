<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\RecordEditorInterface;
use App\Contracts\Database\RowImportInterface;
use App\Data\Database\Export\RawBytes;
use App\Data\Database\Import\ImportBatchResult;
use App\Data\Database\Import\ImportColumn;
use App\Data\Database\Import\ImportTable;
use App\Data\Database\Import\ImportWrite;
use App\Data\Import\DetectedField;
use App\Data\Import\MissingValue;
use App\Enums\DatabaseType;
use App\Enums\DetectedType;
use App\Enums\DriverFeature;
use App\Enums\DuplicateAction;
use App\Enums\ImportValueKind;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\RowRejectedException;

/**
 * Writing rows for an import (RowImportInterface), shared by every driver test.
 */
trait RowImportIntegration
{
    protected function importer(?DatabaseDriverInterface $driver = null): RowImportInterface
    {
        $driver ??= $this->driver;
        $this->assertTrue($driver->capabilities()->supports(DriverFeature::DataImport));
        $this->assertInstanceOf(RowImportInterface::class, $driver);

        return $driver;
    }

    protected function importEngine(): string
    {
        return match ($this->driver->type()) {
            DatabaseType::PostgreSQL, DatabaseType::CockroachDB => 'pgsql',
            DatabaseType::SQLite => 'sqlite',
            DatabaseType::SQLServer => 'sqlsrv',
            default => 'mysql',
        };
    }

    /**
     * dbs_imp: one column of each kind, a unique code and a default.
     */
    protected function createImportTable(): ImportTable
    {
        $this->driver->executeQuery(match ($this->importEngine()) {
            'mysql' => "CREATE TABLE dbs_imp (id BIGINT NOT NULL PRIMARY KEY, code VARCHAR(10) NOT NULL, amount DECIMAL(12,2) NULL, ratio DOUBLE NULL,
                flag TINYINT(1) NULL, day DATE NULL, at DATETIME(3) NULL, note TEXT NULL, data LONGBLOB NULL, status VARCHAR(10) NOT NULL DEFAULT 'new',
                UNIQUE KEY dbs_imp_code (code)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            'pgsql' => "CREATE TABLE dbs_imp (id bigint PRIMARY KEY, code varchar(10) NOT NULL CONSTRAINT dbs_imp_code UNIQUE, amount numeric(12,2), ratio double precision,
                flag boolean, day date, at timestamp(3), note text, data bytea, status varchar(10) NOT NULL DEFAULT 'new')",
            'sqlsrv' => "CREATE TABLE dbs_imp (id bigint NOT NULL PRIMARY KEY, code varchar(10) NOT NULL CONSTRAINT dbs_imp_code UNIQUE, amount decimal(12,2) NULL, ratio float NULL,
                flag bit NULL, day date NULL, at datetime2(3) NULL, note nvarchar(max) NULL, data varbinary(max) NULL, status varchar(10) NOT NULL DEFAULT 'new')",
            default => "CREATE TABLE dbs_imp (id INTEGER PRIMARY KEY, code VARCHAR(10) NOT NULL, amount DECIMAL(12,2), ratio REAL,
                flag BOOLEAN, day DATE, at DATETIME, note TEXT, data BLOB, status VARCHAR(10) NOT NULL DEFAULT 'new', CONSTRAINT dbs_imp_code UNIQUE (code))",
        });

        $table = $this->importer()->importTable($this->table('dbs_imp'));
        $this->assertNotNull($table);

        return $table;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>|null  $key
     */
    protected function beginImportOf(ImportTable $table, array $columns, DuplicateAction $duplicates = DuplicateAction::Report, ?array $key = null, int $timeout = 30): RowImportInterface
    {
        $importer = $this->importer();
        $importer->beginImport(new ImportWrite($table, $columns, $duplicates, $key, $timeout));

        return $importer;
    }

    protected function importedCount(string $table, string $where = '1 = 1'): int
    {
        return $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM '.$table.' WHERE '.$where));
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    protected function importedRows(): array
    {
        $hex = match ($this->importEngine()) {
            'mysql' => 'HEX(data)',
            'pgsql' => "upper(encode(data, 'hex'))",
            'sqlsrv' => 'CONVERT(varchar(max), data, 2)',
            default => 'CASE WHEN data IS NOT NULL THEN hex(data) END',
        };
        $text = match ($this->importEngine()) {
            'mysql' => "CAST(id AS CHAR), CAST(amount AS CHAR), CAST(ratio AS CHAR), CAST(flag AS CHAR), CAST(day AS CHAR), DATE_FORMAT(at, '%Y-%m-%d %H:%i:%s.%f')",
            'pgsql' => "id::text, amount::text, ratio::text, flag::text, day::text, to_char(at, 'YYYY-MM-DD HH24:MI:SS.MS')",
            'sqlsrv' => 'CAST(id AS varchar(20)), CAST(amount AS varchar(20)), CAST(ratio AS varchar(30)), CAST(flag AS varchar(1)), CONVERT(varchar(10), day, 23), CONVERT(varchar(23), at, 121)',
            default => 'CAST(id AS TEXT), CAST(amount AS TEXT), CAST(ratio AS TEXT), CAST(flag AS TEXT), day, at',
        };

        return $this->driver->executeQuery("SELECT {$text}, code, note, {$hex}, status FROM dbs_imp ORDER BY id")->rows;
    }

    public function test_import_rows_of_every_type(): void
    {
        $table = $this->createImportTable();
        $bytes = implode('', array_map('chr', range(0, 255)));
        $flag = $this->importEngine() === 'mysql' ? 1 : true;
        $importer = $this->beginImportOf($table, ['id', 'code', 'amount', 'ratio', 'flag', 'day', 'at', 'note', 'data', 'status']);

        // SQL Server binds at most 2,100 values: 2,000 of them over 10 columns.
        $this->assertSame($this->importEngine() === 'sqlsrv' ? 200 : 500, $importer->maxBatchRows());
        $result = $importer->insertRows([
            [PHP_INT_MIN, 'min', '-9999999999.99', '-1.5', $flag, '2024-02-29', '2024-02-29 13:05:00.123', "emoji 😀 é ' \" \\ \n", new RawBytes($bytes), MissingValue::Value],
            [0, 'zero', '0.00', '0', $flag === 1 ? 0 : false, '1999-12-31', '2000-01-01 00:00:00', '', new RawBytes(''), 'set'],
            [PHP_INT_MAX, 'max', null, null, null, null, null, null, null, MissingValue::Value],
        ]);
        $importer->commitImport();
        $importer->endImport();

        $this->assertEquals(new ImportBatchResult(3, 0, 0), $result);
        $rows = $this->importedRows();
        $this->assertCount(3, $rows);
        $this->assertSame((string) PHP_INT_MIN, (string) $rows[0][0]);
        $this->assertSame('-9999999999.99', (string) $rows[0][1]);
        $this->assertEquals(-1.5, (float) $rows[0][2]);
        $this->assertContains((string) $rows[0][3], ['1', 'true']);
        $this->assertSame('2024-02-29', (string) $rows[0][4]);
        $this->assertStringStartsWith('2024-02-29 13:05:00'.($this->importEngine() === 'sqlite' ? '' : '.123'), (string) $rows[0][5]);
        $this->assertSame(['min', "emoji 😀 é ' \" \\ \n", strtoupper(bin2hex($bytes)), 'new'], array_slice($rows[0], 6));
        $this->assertSame('0', (string) $rows[1][0]);
        $this->assertSame(['zero', '', '', 'set'], array_slice($rows[1], 6));
        $this->assertSame((string) PHP_INT_MAX, (string) $rows[2][0]);
        $this->assertSame([null, null, null, null, null], array_slice($rows[2], 1, 5));
        $this->assertSame(['max', null, null, 'new'], array_slice($rows[2], 6));
    }

    public function test_a_bad_batch_changes_nothing_and_the_rest_can_go_on(): void
    {
        $importer = $this->beginImportOf($this->createImportTable(), ['id', 'code']);

        try {
            $importer->insertRows([[1, 'a'], [1, 'b'], [3, 'c']]);
            $this->fail('Expected the batch to be rejected.');
        } catch (RowRejectedException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }

        $this->assertEquals(new ImportBatchResult(1, 0, 0), $importer->insertRows([[1, 'a']]));
        $importer->commitImport();
        $importer->endImport();

        $this->assertSame(1, $this->importedCount('dbs_imp'));
    }

    public function test_keep_and_update_count_rows(): void
    {
        $table = $this->createImportTable();
        $rows = [[1, 'a', 'same'], [2, 'b', 'new'], [3, 'c', 'x']];

        foreach ([[DuplicateAction::Keep, new ImportBatchResult(1, 0, 2), 'old'], [DuplicateAction::Update, new ImportBatchResult(1, 2, 0), 'new']] as [$action, $expected, $note]) {
            $this->driver->executeQuery('DELETE FROM dbs_imp');
            $this->driver->executeQuery("INSERT INTO dbs_imp (id, code, note) VALUES (1, 'a', 'same'), (2, 'b', 'old')");
            $importer = $this->beginImportOf($table, ['id', 'code', 'note'], $action, ['id']);
            $this->assertEquals($expected, $importer->insertRows($rows), $action->value);
            $importer->commitImport();
            $importer->endImport();

            $this->assertSame(3, $this->importedCount('dbs_imp'));
            $this->assertSame(1, $this->importedCount('dbs_imp', "id = 2 AND note = '{$note}'"), $action->value);
        }
    }

    public function test_rolling_back_leaves_nothing(): void
    {
        $importer = $this->beginImportOf($this->createImportTable(), ['id', 'code']);
        $importer->insertRows([[1, 'a'], [2, 'b']]);
        $importer->rollBackImport();
        $importer->endImport();

        $this->assertSame(0, $this->importedCount('dbs_imp'));
    }

    public function test_ending_restores_the_session(): void
    {
        $mode = $this->importEngine() === 'mysql' ? $this->driver->executeQuery('SELECT @@SESSION.sql_mode')->rows[0][0] : null;
        $importer = $this->beginImportOf($this->createImportTable(), ['id', 'code']);
        $importer->insertRows([[1, 'a']]);
        // Ending without a commit undoes the rows.
        $importer->endImport();

        $this->assertFalse($this->driver->inTransaction());
        $this->assertSame(0, $this->importedCount('dbs_imp'));

        if ($mode !== null) {
            $this->assertSame($mode, $this->driver->executeQuery('SELECT @@SESSION.sql_mode')->rows[0][0]);
        }

        // Nothing is open any more.
        $this->expectException(DatabaseDriverException::class);
        $importer->insertRows([[2, 'b']]);
    }

    public function test_too_long_and_out_of_range_values_are_rejected(): void
    {
        if ($this->importEngine() === 'sqlite') {
            $this->markTestSkipped('SQLite keeps any value; the import checks values before (CellConverter).');
        }

        $importer = $this->beginImportOf($this->createImportTable(), ['id', 'code', 'amount', 'day']);

        foreach ([[1, 'abcdefghijk', null, null], [1, 'a', '12345678901.00', null], [1, 'a', null, '2023-02-29']] as $row) {
            try {
                $importer->insertRows([$row]);
                $this->fail('Expected the row to be rejected: '.json_encode($row));
            } catch (RowRejectedException) {
                // expected
            }
        }

        $importer->insertRows([[1, 'abcdefghij', '1234567890.12', '2024-02-29']]);
        $importer->commitImport();
        $importer->endImport();
        $this->assertSame(1, $this->importedCount('dbs_imp'));
    }

    public function test_a_lock_timeout_is_not_a_bad_row(): void
    {
        $table = $this->createImportTable();
        $other = $this->makeDriver();
        $this->assertInstanceOf(RecordEditorInterface::class, $other);
        $other->connect($this->config());
        $other->beginTransaction();
        $other->executeQuery("INSERT INTO dbs_imp (id, code) VALUES (5, 'other')");

        try {
            $importer = $this->beginImportOf($table, ['id', 'code'], timeout: 2);
            $importer->insertRows([[5, 'mine']]);
            $this->fail('Expected the import to wait for the lock and give up.');
        } catch (DatabaseDriverException $exception) {
            $this->assertNotInstanceOf(RowRejectedException::class, $exception);
        } finally {
            $this->importer()->endImport();
            $other->rollBackTransaction();
            $other->disconnect();
        }
    }

    public function test_a_row_over_the_packet_limit_is_rejected(): void
    {
        if ($this->importEngine() !== 'mysql') {
            $this->markTestSkipped('Only MySQL and MariaDB drop the connection for a large packet.');
        }

        $value = $this->driver->executeQuery('SELECT @@max_allowed_packet')->rows[0][0];
        $this->assertIsNumeric($value);
        $packet = (int) $value;

        if ($packet > 64 * 1024 * 1024) {
            $this->markTestSkipped('max_allowed_packet is too large to test here.');
        }

        $importer = $this->beginImportOf($this->createImportTable(), ['id', 'code', 'data']);

        try {
            $importer->insertRows([[1, 'a', new RawBytes(str_repeat('x', $packet))]]);
            $this->fail('Expected the row to be rejected.');
        } catch (RowRejectedException $exception) {
            $this->assertStringContainsString('max_allowed_packet', $exception->getMessage());
        }

        // Rows that fit, also together beyond the limit, still go in.
        $half = new RawBytes(str_repeat('y', intdiv($packet, 2)));
        $this->assertEquals(new ImportBatchResult(3, 0, 0), $importer->insertRows([[2, 'b', $half], [3, 'c', $half], [4, 'd', $half]]));
        $importer->commitImport();
        $importer->endImport();
        $this->assertSame(3, $this->importedCount('dbs_imp'));
    }

    public function test_a_failed_commit_leaves_nothing(): void
    {
        if (in_array($this->importEngine(), ['mysql', 'sqlsrv'], true) || $this->driver->type() === DatabaseType::CockroachDB) {
            // CockroachDB: a COMMIT that fails with 40001 is test_a_retry_error_fails_the_import_and_keeps_nothing.
            $this->markTestSkipped('MySQL, MariaDB, SQL Server and CockroachDB have no deferred constraints.');
        }

        $this->driver->executeQuery('CREATE TABLE dbs_parent (id INTEGER PRIMARY KEY)');
        $this->driver->executeQuery('CREATE TABLE dbs_child (id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES dbs_parent (id) DEFERRABLE INITIALLY DEFERRED)');
        $table = $this->importer()->importTable($this->table('dbs_child'));
        $this->assertNotNull($table);
        $importer = $this->beginImportOf($table, ['id', 'parent_id']);
        $importer->insertRows([[1, 99]]);

        try {
            $importer->commitImport();
            $this->fail('Expected the commit to fail.');
        } catch (DatabaseDriverException $exception) {
            $this->assertNotInstanceOf(RowRejectedException::class, $exception);
        } finally {
            $importer->endImport();
        }

        $this->assertFalse($this->driver->inTransaction());
        $this->assertSame(0, $this->importedCount('dbs_child'));
    }

    public function test_sequences_move_forward_only(): void
    {
        if ($this->importEngine() !== 'pgsql') {
            $this->markTestSkipped('Only PostgreSQL keeps sequences apart from the table.');
        }

        // CockroachDB's serial is unique_rowid(), with no sequence: only identity has one there.
        $cockroach = $this->driver->type() === DatabaseType::CockroachDB;

        if (! $cockroach) {
            $this->driver->executeQuery('CREATE TABLE dbs_seq (id serial PRIMARY KEY, v text)');
        }

        $this->driver->executeQuery('CREATE TABLE dbs_ident (id integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY, v text)');
        $next = fn (string $table): int => $this->firstInt($this->driver->executeQuery("SELECT nextval(pg_get_serial_sequence('{$table}', 'id'))"));

        foreach ($cockroach ? ['dbs_ident'] : ['dbs_seq', 'dbs_ident'] as $name) {
            $table = $this->importer()->importTable($this->table($name));
            $this->assertNotNull($table);
            $importer = $this->beginImportOf($table, ['id', 'v']);
            $importer->insertRows([[10, 'a'], [7, 'b']]);
            $importer->commitImport();
            $importer->endImport();
            $this->assertSame(11, $next($name), $name);

            $this->driver->executeQuery("SELECT setval(pg_get_serial_sequence('{$name}', 'id'), 100)");
            $importer = $this->beginImportOf($table, ['id', 'v']);
            $importer->insertRows([[50, 'c']]);
            $importer->commitImport();
            $importer->endImport();
            $this->assertSame(101, $next($name), $name);
        }
    }

    public function test_a_table_without_transactions_is_reported(): void
    {
        if ($this->importEngine() !== 'mysql') {
            $this->markTestSkipped('Only MySQL and MariaDB have tables without transactions.');
        }

        $this->driver->executeQuery('CREATE TABLE dbs_flat (id INT NOT NULL PRIMARY KEY) ENGINE=MyISAM');
        $table = $this->importer()->importTable($this->table('dbs_flat'));
        $this->assertNotNull($table);
        $this->assertFalse($table->transactional);
        $this->assertTrue($this->createImportTable()->transactional);

        $importer = $this->beginImportOf($table, ['id']);
        $this->assertSame(1, $importer->maxBatchRows());
        $importer->endImport();
    }

    public function test_generated_columns_and_keys_are_described(): void
    {
        $this->driver->executeQuery(match ($this->importEngine()) {
            'mysql' => 'CREATE TABLE dbs_gen (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, a INT NOT NULL, b VARCHAR(20) NULL, twice INT AS (a * 2) VIRTUAL,
                UNIQUE KEY z_ab (a, b), UNIQUE KEY y_b (b))',
            'pgsql' => 'CREATE TABLE dbs_gen (id serial PRIMARY KEY, a int NOT NULL, b varchar(20), twice int GENERATED ALWAYS AS (a * 2) STORED,
                CONSTRAINT z_ab UNIQUE (a, b), CONSTRAINT y_b UNIQUE (b))',
            'sqlsrv' => 'CREATE TABLE dbs_gen (id int IDENTITY(1,1) PRIMARY KEY, a int NOT NULL, b varchar(20) NULL, twice AS (a * 2),
                CONSTRAINT z_ab UNIQUE (a, b), CONSTRAINT y_b UNIQUE (b))',
            default => 'CREATE TABLE dbs_gen (id INTEGER PRIMARY KEY, a INT NOT NULL, b VARCHAR(20), twice INT GENERATED ALWAYS AS (a * 2) VIRTUAL,
                CONSTRAINT z_ab UNIQUE (a, b), CONSTRAINT y_b UNIQUE (b))',
        });

        if ($this->importEngine() !== 'mysql') {
            $this->driver->executeQuery('CREATE UNIQUE INDEX dbs_gen_partial ON dbs_gen (a) WHERE a > 0');
        }

        if (in_array($this->importEngine(), ['pgsql', 'sqlite'], true)) {
            $this->driver->executeQuery('CREATE UNIQUE INDEX dbs_gen_lower ON dbs_gen (lower(b))');
        }

        $table = $this->importer()->importTable($this->table('dbs_gen'));
        $this->assertNotNull($table);
        $this->assertSame([['id'], ['b'], ['a', 'b']], $table->keys);
        $columns = array_combine(array_map(static fn (ImportColumn $column): string => $column->name, $table->columns), $table->columns);
        $this->assertSame(['id', 'a', 'b', 'twice'], array_keys($columns));
        $this->assertTrue($columns['twice']->generated);
        $this->assertFalse($columns['a']->generated);
        $this->assertTrue($columns['id']->hasDefault);
        $this->assertFalse($columns['a']->hasDefault);
        $this->assertFalse($columns['a']->nullable);
        $this->assertSame(ImportValueKind::Integer, $columns['a']->kind);
        $this->assertSame(ImportValueKind::Text, $columns['b']->kind);

        $kinds = array_map(static fn (ImportColumn $column): array => [$column->kind, $column->scale], $this->createImportTable()->columns);
        $this->assertEquals([
            [ImportValueKind::Integer, null], [ImportValueKind::Text, null], [ImportValueKind::Decimal, 2], [ImportValueKind::Float, null],
            [$this->importEngine() === 'mysql' ? ImportValueKind::Integer : ImportValueKind::Boolean, null], [ImportValueKind::Date, null],
            [ImportValueKind::DateTime, $this->importEngine() === 'sqlite' ? null : 3], [ImportValueKind::Text, null], [ImportValueKind::Binary, null], [ImportValueKind::Text, null],
        ], $kinds);

        $this->assertNull($this->importer()->importTable($this->table('dbs_missing')));
        $this->assertSame(64, strlen($table->version()));
        $this->assertSame($table->version(), $this->importer()->importTable($this->table('dbs_gen'))?->version());
    }

    public function test_column_types_for_new_tables(): void
    {
        $types = [];

        foreach ([
            new DetectedField('a', DetectedType::Integer, digits: 5),
            new DetectedField('a', DetectedType::Integer, digits: 20),
            new DetectedField('a', DetectedType::Decimal, digits: 5, scale: 2),
            new DetectedField('a', DetectedType::Boolean),
            new DetectedField('a', DetectedType::Date),
            new DetectedField('a', DetectedType::DateTime),
            new DetectedField('a', DetectedType::Text, maxLength: 100),
            new DetectedField('a', DetectedType::Text, maxLength: 101),
            new DetectedField('a', DetectedType::Binary),
        ] as $field) {
            $types[] = $this->importer()->importColumnType($field);
        }

        $this->assertSame(match ($this->importEngine()) {
            'mysql' => ['bigint', 'decimal(20,0)', 'decimal(9,2)', 'tinyint(1)', 'date', 'datetime', 'varchar(255)', 'longtext', 'longblob'],
            'pgsql' => ['bigint', 'numeric(20,0)', 'numeric(9,2)', 'boolean', 'date', 'timestamp', 'varchar(255)', 'text', 'bytea'],
            'sqlsrv' => ['bigint', 'decimal(20,0)', 'decimal(9,2)', 'bit', 'date', 'datetime2', 'nvarchar(255)', 'nvarchar(max)', 'varbinary(max)'],
            default => ['INTEGER', 'TEXT', 'NUMERIC', 'INTEGER', 'TEXT', 'TEXT', 'TEXT', 'TEXT', 'BLOB'],
        }, $types);
    }
}
