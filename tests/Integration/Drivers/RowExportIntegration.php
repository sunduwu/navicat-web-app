<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Contracts\Database\DatabaseDriverInterface;
use App\Contracts\Database\RowExportInterface;
use App\Data\Database\Export\ExportRowStream;
use App\Data\Database\Export\RawBytes;
use App\Data\Database\Query\FilterCondition;
use App\Data\Database\Query\RowFilter;
use App\Data\Database\Query\SortClause;
use App\Data\Database\Query\TableDataRequest;
use App\Enums\DatabaseType;
use App\Enums\DriverFeature;
use App\Enums\FilterOperator;
use App\Enums\SortDirection;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Export\ExportFailedException;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Reading rows for an export (RowExportInterface), shared by every driver test.
 */
trait RowExportIntegration
{
    protected function exporter(?DatabaseDriverInterface $driver = null): RowExportInterface
    {
        $driver ??= $this->driver;
        $this->assertTrue($driver->capabilities()->supports(DriverFeature::DataExport));
        $this->assertInstanceOf(RowExportInterface::class, $driver);

        return $driver;
    }

    protected function isSqlite(): bool
    {
        return $this->driver->type() === DatabaseType::SQLite;
    }

    protected function isPostgres(): bool
    {
        return in_array($this->driver->type(), [DatabaseType::PostgreSQL, DatabaseType::CockroachDB], true);
    }

    /**
     * dbs_numbers(n, half, label): 1 to $count, inserted in batches.
     */
    protected function createNumbers(int $count): void
    {
        $this->driver->executeQuery('CREATE TABLE dbs_numbers (n INT NOT NULL PRIMARY KEY, half INT NOT NULL, label VARCHAR(250) NOT NULL)');

        foreach (array_chunk(range(1, $count), 3000) as $chunk) {
            $this->driver->executeQuery('INSERT INTO dbs_numbers (n, half, label) VALUES '.implode(', ', array_map(
                static fn (int $n): string => sprintf("(%d, %d, 'row %d %s')", $n, intdiv($n, 2), $n, str_repeat('x', 200)),
                $chunk,
            )));
        }
    }

    /**
     * @return list<list<bool|int|float|string|RawBytes|null>>
     */
    protected function rowsOf(ExportRowStream $stream): array
    {
        $rows = [];

        foreach ($stream->rows as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    protected function scalar(bool|int|float|string|RawBytes|null $value): bool|int|float|string
    {
        $this->assertIsScalar($value);

        return $value;
    }

    public function test_export_streams_more_rows_than_any_cap(): void
    {
        $this->createNumbers(60000);
        $exporter = $this->exporter();
        $exporter->beginExport(60);
        $stream = $exporter->streamTable($this->table('dbs_numbers'), new TableDataRequest);
        $this->assertSame(['n', 'half', 'label'], array_map(static fn ($column): string => $column->name, $stream->columns));
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $count = $sum = 0;

        foreach ($stream->rows as $row) {
            $count++;
            $sum += (int) $this->scalar($row[0]);
        }

        $this->assertSame(60000, $count);
        $this->assertSame(1800030000, $sum);
        $this->assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before);
        $exporter->endExport();
    }

    public function test_export_applies_filter_sort_search_and_columns(): void
    {
        $exporter = $this->exporter();
        $exporter->beginExport(30);

        $this->assertSame([['Edsger', 3], ['Ada', 1]], $this->rowsOf($exporter->streamTable($this->table('dbs_customers'), new TableDataRequest(
            page: 2,
            perPage: 1,
            orderBy: [new SortClause('id', SortDirection::Descending)],
            columns: ['name', 'id'],
            filter: new RowFilter([new FilterCondition('name', FilterOperator::NotEquals, 'Grace')]),
            search: 'EXAMPLE.test',
        ))), 'The page of the request is ignored.');

        try {
            $exporter->streamTable($this->table('dbs_customers'), new TableDataRequest(columns: ['nope']));
            $this->fail('Expected the unknown column to be refused.');
        } catch (QueryExecutionException $exception) {
            $this->assertSame('Unknown column "nope".', $exception->getMessage());
        }

        $exporter->endExport();
    }

    public function test_export_reads_a_view(): void
    {
        $exporter = $this->exporter();
        $exporter->beginExport(30);
        $this->assertCount(2, $this->rowsOf($exporter->streamTable($this->table('dbs_big_customers'), new TableDataRequest)));
        $exporter->endExport();
    }

    public function test_export_reads_rows_by_key(): void
    {
        $this->createNumbers(3000);
        $exporter = $this->exporter();
        $exporter->beginExport(30);
        $sorted = new TableDataRequest(orderBy: [new SortClause('n', SortDirection::Ascending)], columns: ['n']);

        $odd = range(1, 2999, 2);
        $single = $this->rowsOf($exporter->streamTable($this->table('dbs_numbers'), $sorted, array_map(static fn (int $n): array => ['n' => $n], $odd)));
        $this->assertSame($odd, array_map(fn (array $row): int => (int) $this->scalar($row[0]), $single));

        // The second half of each pair is wrong for every other row; keys may be text.
        $composite = $this->rowsOf($exporter->streamTable($this->table('dbs_numbers'), $sorted, array_map(
            static fn (int $n): array => ['n' => (string) $n, 'half' => $n % 2 === 0 ? (string) intdiv($n, 2) : '-1'],
            range(1, 1500),
        )));
        $this->assertSame(range(2, 1500, 2), array_map(fn (array $row): int => (int) $this->scalar($row[0]), $composite));
        $exporter->endExport();
    }

    public function test_export_binary_is_whole(): void
    {
        $type = match (true) {
            $this->isPostgres() => 'bytea',
            $this->isSqlite() => 'BLOB',
            default => 'LONGBLOB',
        };
        $bytes = random_bytes(100000);
        $quote = $this->isPostgres() ? static fn (string $b): string => "'\\x".bin2hex($b)."'" : static fn (string $b): string => "X'".bin2hex($b)."'";
        $this->driver->executeQuery("CREATE TABLE dbs_files (id INT PRIMARY KEY, body {$type})");
        $this->driver->executeQuery('INSERT INTO dbs_files VALUES (1, '.$quote($bytes).'), (2, '.$quote('plain text').'), (3, NULL)');

        $exporter = $this->exporter();
        $exporter->beginExport(30);
        $rows = $this->rowsOf($exporter->streamTable($this->table('dbs_files'), new TableDataRequest(orderBy: [new SortClause('id', SortDirection::Ascending)])));
        $this->assertEquals([new RawBytes($bytes), new RawBytes('plain text'), null], array_column($rows, 1));
        $exporter->endExport();
    }

    public function test_export_values_are_exact(): void
    {
        $double = match (true) {
            $this->isPostgres() => 'double precision',
            $this->isSqlite() => 'REAL',
            default => 'DOUBLE',
        };
        $big = $this->isPostgres() || $this->isSqlite() ? 'NUMERIC(20)' : 'BIGINT UNSIGNED';
        $text = $this->isSqlite() ? 'TEXT' : 'DECIMAL(30,5)';
        $this->driver->executeQuery("CREATE TABLE dbs_exact (a VARCHAR(20), b VARCHAR(20), big {$big}, dec_value {$text}, dbl {$double}, zeros VARCHAR(20))");
        $this->driver->executeQuery("INSERT INTO dbs_exact VALUES (NULL, '', ".($this->isSqlite() ? '9007199254740993' : '18446744073709551615').", '12345678901234.56789', 0.1, '00012')");

        $exporter = $this->exporter();
        $exporter->beginExport(30);
        $stream = $exporter->streamTable($this->table('dbs_exact'), new TableDataRequest);
        [$row] = $this->rowsOf($stream);
        $this->assertNull($row[0]);
        $this->assertSame('', $row[1]);
        $this->assertSame($this->isSqlite() ? '9007199254740993' : '18446744073709551615', (string) $this->scalar($row[2]));
        $this->assertSame('12345678901234.56789', $row[3]);
        $this->assertSame(0.1, (float) $this->scalar($row[4]));
        $this->assertSame('00012', $row[5]);
        $numeric = array_map(static fn ($column): bool => $column->numeric, $stream->columns);
        $this->assertFalse($numeric[0]);
        $this->assertFalse($numeric[5]);

        if (! $this->isSqlite()) {
            $this->assertSame([false, false, true, true, true, false], $numeric);
        }

        $exporter->endExport();
    }

    public function test_export_sees_one_moment(): void
    {
        if ($this->isSqlite()) {
            $this->driver->executeQuery('PRAGMA journal_mode = WAL');
        }

        $other = $this->makeDriver();
        $other->connect($this->config());
        $exporter = $this->exporter();
        $exporter->beginExport(30);
        $other->executeQuery("INSERT INTO dbs_customers (name, email) VALUES ('Late', 'late@example.test')");
        $other->disconnect();

        $this->assertCount(3, $this->rowsOf($exporter->streamTable($this->table('dbs_customers'), new TableDataRequest)));
        $exporter->endExport();
        $this->assertSame(4, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM dbs_customers')));
    }

    #[TestWith(["INSERT INTO dbs_customers (name, email) VALUES ('x', 'x')"])]
    #[TestWith(['DROP TABLE dbs_orders'])]
    #[TestWith(['SELECT 1; DROP TABLE dbs_orders'])]
    #[TestWith(['COMMIT; DROP TABLE dbs_orders'])]
    #[TestWith(['COMMIT'])]
    public function test_query_export_cannot_write(string $sql): void
    {
        $this->assertExportRefused($sql);
    }

    protected function assertExportRefused(string $sql): void
    {
        $exporter = $this->exporter();
        $exporter->beginExport(30);

        try {
            $this->rowsOf($exporter->streamQuery($sql));
            $this->fail('Expected the statement to be refused.');
        } catch (DatabaseDriverException|ExportFailedException) {
            // Refused by the server, or it gave no rows.
        } finally {
            $exporter->endExport();
        }

        $this->assertSame(3, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM dbs_customers')));
        $this->assertSame(1, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM dbs_orders')));
        $this->assertSame(1, $this->driver->executeQuery('UPDATE dbs_customers SET note = ? WHERE id = 1', [uniqid()])->affectedRows, 'The connection can write again.');
    }

    public function test_query_export_rejects_statement_without_rows(): void
    {
        $exporter = $this->exporter();
        $exporter->beginExport(30);

        try {
            $exporter->streamQuery($this->isSqlite() ? 'PRAGMA foreign_keys = ON' : 'SET @x = 1');
            $this->fail('Expected the statement to be refused.');
        } catch (ExportFailedException $exception) {
            $this->assertSame('no_rows_returned', $exception->errorCode);
        } catch (QueryExecutionException) {
            $this->assertTrue($this->isPostgres(), 'PostgreSQL has no such statement.');
        } finally {
            $exporter->endExport();
        }
    }

    public function test_query_export_streams_every_row(): void
    {
        $this->createNumbers(3000);
        $exporter = $this->exporter();
        $exporter->beginExport(30);
        $stream = $exporter->streamQuery("SELECT n, half AS n, 'a?b:c' AS t FROM dbs_numbers ORDER BY 1");
        $rows = $this->rowsOf($stream);

        $this->assertSame(['n', 'n', 't'], array_map(static fn ($column): string => $column->name, $stream->columns));
        $this->assertCount(3000, $rows);
        $this->assertEquals([3000, 1500, 'a?b:c'], $rows[2999]);

        $empty = $exporter->streamQuery('SELECT n FROM dbs_numbers WHERE n < 0');
        $this->assertSame(['n'], array_map(static fn ($column): string => $column->name, $empty->columns));
        $this->assertSame([], $this->rowsOf($empty));
        $exporter->endExport();
    }

    public function test_export_can_be_abandoned_half_way(): void
    {
        $this->createNumbers(60000);
        $exporter = $this->exporter();
        $exporter->beginExport(30);

        foreach ($exporter->streamTable($this->table('dbs_numbers'), new TableDataRequest)->rows as $row) {
            break;
        }

        $exporter->endExport();
        $this->assertSame(1, $this->driver->executeQuery("UPDATE dbs_customers SET note = 'ok' WHERE id = 1")->affectedRows);
    }
}
