<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\RowExportInterface;
use App\Data\Database\Export\TableStructure;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\SortClause;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Export\SqlExportOptions;
use App\Enums\DatabaseType;
use App\Enums\SortDirection;
use App\Enums\SqlExportContent;
use App\Services\Export\SqlScript;
use App\Services\Export\Writers\SqlWriter;
use App\Support\Sql\SqlDialect;
use App\Support\Sql\SqlSplitter;

/**
 * SQL exports read back into a second scratch database with the app's own splitter and
 * driver, and compared with the source.
 */
trait SqlExportIntegration
{
    /**
     * A driver connected to a second, empty scratch database that tearDown drops.
     */
    abstract protected function emptyDatabase(): DatabaseDriverInterface;

    /**
     * Creates dbs_types: the engine's common types, an automatic id, a generated column,
     * a default, a check, a unique key, an index, comments where there are any, and rows
     * with awkward values. Its id 7 was the last one given out and is deleted.
     */
    abstract protected function createTypesTable(): void;

    /**
     * @param  list<string>  $tables
     * @return array{string, list<string>} The script and what it leaves out.
     */
    protected function sqlExport(array $tables, SqlExportOptions $options = new SqlExportOptions): array
    {
        $driver = $this->driver;
        $this->assertInstanceOf(RowExportInterface::class, $driver);
        $path = (string) tempnam(sys_get_temp_dir(), 'dbs_export_');
        $writer = SqlWriter::for($driver);
        $driver->beginExport(60);

        try {
            $writer->open($path);
            $omitted = (new SqlScript($driver, $writer, $options))->tables(
                array_map($this->table(...), $tables),
                static function (TableReference $table, TableStructure $structure) use ($driver, $writer): void {
                    if ($structure->insertColumns === []) {
                        return; // as ExportRunner does
                    }

                    $stream = $driver->streamTable($table, new TableDataRequest(columns: $structure->insertColumns));
                    $writer->startTable($table->name, $stream->columns);

                    foreach ($stream->rows as $row) {
                        $writer->row($row);
                    }

                    $writer->endTable();
                },
            );
            $writer->close();

            return [(string) file_get_contents($path), $omitted];
        } finally {
            $writer->abort();
            $driver->endExport();
            @unlink($path);
        }
    }

    protected function runScript(DatabaseDriverInterface $target, string $sql): void
    {
        foreach ((new SqlSplitter(SqlDialect::for($target->type())))->split($sql) as $statement) {
            $target->executeQuery($statement->sql);
        }
    }

    protected function tableIn(DatabaseDriverInterface $target, string $name): TableReference
    {
        return new TableReference($name, $this->fixtureSchema(), $this->isSqlite() ? 'main' : $this->restoreDatabaseName());
    }

    abstract protected function restoreDatabaseName(): string;

    protected function assertSameTable(string $name, DatabaseDriverInterface $target): void
    {
        $source = $this->table($name);
        $copy = $this->tableIn($target, $name);
        $this->assertEquals($this->driver->getColumns($source), $target->getColumns($copy), $name.': columns');
        $this->assertEquals($this->driver->getIndexes($source), $target->getIndexes($copy), $name.': indexes');
        $keys = static fn (DatabaseDriverInterface $driver, TableReference $table): array => array_map(
            static fn ($key): array => [$key->name, $key->columns, $key->referencedTable->name, $key->referencedColumns, $key->onUpdate, $key->onDelete],
            $driver->getForeignKeys($table),
        );
        $this->assertSame($keys($this->driver, $source), $keys($target, $copy), $name.': foreign keys');
        // Exactly: '' is not NULL, and 1 is not 1.0.
        $this->assertSame(var_export($this->allRows($this->driver, $source), true), var_export($this->allRows($target, $copy), true), $name.': rows');
    }

    /**
     * @return list<list<mixed>>
     */
    private function allRows(DatabaseDriverInterface $driver, TableReference $table): array
    {
        // The two sessions have different time zones on purpose; compare the moments.
        match ($driver->type()) {
            DatabaseType::PostgreSQL, DatabaseType::CockroachDB => $driver->executeQuery("SET timezone = 'UTC'"),
            DatabaseType::MySQL, DatabaseType::MariaDB => $driver->executeQuery("SET SESSION time_zone = '+00:00'"),
            default => null,
        };

        $exporter = $this->exporter($driver);
        $exporter->beginExport(30);

        try {
            return $this->rowsOf($exporter->streamTable($table, new TableDataRequest(orderBy: [new SortClause('id', SortDirection::Ascending)])));
        } finally {
            $exporter->endExport();
        }
    }

    public function test_sql_export_restores_to_the_same_data(): void
    {
        $this->createTypesTable();
        [$sql] = $this->sqlExport(['dbs_customers', 'dbs_orders', 'dbs_types']);
        $target = $this->emptyDatabase();
        $this->runScript($target, $sql);

        foreach (['dbs_customers', 'dbs_orders', 'dbs_types'] as $table) {
            $this->assertSameTable($table, $target);
        }

        $this->assertGreaterThanOrEqual(2, count($this->allRows($target, $this->tableIn($target, 'dbs_types'))));
        $target->executeQuery("INSERT INTO dbs_types (label) VALUES ('next')");
        $this->assertSame(8, $this->firstInt($target->executeQuery("SELECT id FROM dbs_types WHERE label = 'next'")));
        $target->executeQuery("INSERT INTO dbs_customers (name, email) VALUES ('next', 'next@example.test')");
        $this->assertSame(4, $this->firstInt($target->executeQuery("SELECT id FROM dbs_customers WHERE name = 'next'")));

        // Again over the tables that now exist, which reference each other.
        [$again] = $this->sqlExport(['dbs_customers', 'dbs_orders'], new SqlExportOptions(dropTables: true));
        $this->runScript($target, $again);
        $this->assertSameTable('dbs_orders', $target);
        $this->assertSameTable('dbs_customers', $target);
        $target->disconnect();
    }

    public function test_export_with_foreign_keys_restores_in_any_table_order(): void
    {
        [$sql] = $this->sqlExport(['dbs_orders', 'dbs_customers']);
        $target = $this->emptyDatabase();
        $this->runScript($target, $sql);
        $this->assertSameTable('dbs_orders', $target);
        $this->assertSameTable('dbs_customers', $target);
        $target->disconnect();
    }

    public function test_structure_and_data_can_be_exported_apart(): void
    {
        [$structure] = $this->sqlExport(['dbs_customers'], new SqlExportOptions(SqlExportContent::Structure));
        [$data] = $this->sqlExport(['dbs_customers'], new SqlExportOptions(SqlExportContent::Data));
        $this->assertStringNotContainsString('INSERT INTO', $structure);
        $this->assertStringNotContainsString('CREATE ', $data);

        $target = $this->emptyDatabase();
        $this->runScript($target, $structure);
        $this->assertSame([], $this->allRows($target, $this->tableIn($target, 'dbs_customers')));
        $this->runScript($target, $data);
        $this->assertSameTable('dbs_customers', $target);
        $target->executeQuery("INSERT INTO dbs_customers (name, email) VALUES ('next', 'next@example.test')");
        $this->assertSame(4, $this->firstInt($target->executeQuery("SELECT id FROM dbs_customers WHERE name = 'next'")));
        $target->disconnect();
    }

    public function test_a_view_gives_its_rows_only(): void
    {
        [$sql, $omitted] = $this->sqlExport(['dbs_big_customers']);
        $this->assertStringNotContainsString('CREATE ', $sql);
        $this->assertStringContainsString('INSERT INTO', $sql);
        $this->assertSame(['"dbs_big_customers" is a view: the file has its rows but does not create it.'], $omitted);
    }

    public function test_omitted_parts_are_reported(): void
    {
        $this->createTrigger();
        [$sql, $omitted] = $this->sqlExport(['dbs_customers']);
        $this->assertContains('The trigger "dbs_touch" of "dbs_customers" is not in the file.', $omitted);
        $this->assertStringContainsString('-- The trigger "dbs_touch" of "dbs_customers" is not in the file.', $sql);

        [, $omitted] = $this->sqlExport(['dbs_customers'], new SqlExportOptions(SqlExportContent::Data));
        $this->assertSame([], $omitted);
    }

    abstract protected function createTrigger(): void;
}
