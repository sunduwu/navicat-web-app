<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use App\Data\Database\Export\RawBytes;
use App\Data\Database\Import\ImportColumn;
use App\Enums\DatabaseType;
use App\Enums\ImportDateOrder;
use App\Enums\ImportValueKind;
use App\Exceptions\Import\ValueRejected;
use App\Services\Import\CellConverter;
use PHPUnit\Framework\TestCase;

class CellConverterTest extends TestCase
{
    private static function column(ImportValueKind $kind, ?int $scale = null, string $type = 'x'): ImportColumn
    {
        return new ImportColumn('c', $type, $kind, $scale, true, false, false);
    }

    private function convert(
        string|bool|RawBytes|null $value,
        ImportValueKind $kind,
        ?int $scale = null,
        DatabaseType $engine = DatabaseType::MySQL,
        ImportDateOrder $order = ImportDateOrder::Iso,
        string $type = 'x',
    ): string|int|bool|RawBytes|null {
        return (new CellConverter($engine, $order))->convert($value, self::column($kind, $scale, $type));
    }

    private function rejected(
        string|bool|RawBytes|null $value,
        ImportValueKind $kind,
        ?int $scale = null,
        DatabaseType $engine = DatabaseType::MySQL,
        ImportDateOrder $order = ImportDateOrder::Iso,
        string $type = 'x',
    ): string {
        try {
            $this->convert($value, $kind, $scale, $engine, $order, $type);
        } catch (ValueRejected $exception) {
            return $exception->getMessage();
        }

        $this->fail('Expected '.json_encode($value).' to be rejected as '.$kind->value);
    }

    public function test_integers(): void
    {
        $this->assertSame(-20, $this->convert('-20', ImportValueKind::Integer));
        $this->assertSame(5, $this->convert('+5', ImportValueKind::Integer));
        $this->assertSame(3, $this->convert('3.0', ImportValueKind::Integer));
        $this->assertSame(1000, $this->convert('1e3', ImportValueKind::Integer));
        $this->assertSame(12, $this->convert(' 12 ', ImportValueKind::Integer));
        $this->assertSame(PHP_INT_MIN, $this->convert((string) PHP_INT_MIN, ImportValueKind::Integer));
        $this->assertSame('12345678901234567890', $this->convert('12345678901234567890', ImportValueKind::Integer));
        $this->assertSame(1, $this->convert(true, ImportValueKind::Integer));
        $this->assertSame(0, $this->convert(false, ImportValueKind::Integer));
        $this->assertSame(1, $this->convert('TRUE', ImportValueKind::Integer, type: 'tinyint(1)'));

        $this->assertSame('“1.5” is not a whole number.', $this->rejected('1.5', ImportValueKind::Integer));

        foreach (['abc', '', '0x1', '1.', '--1', 'true'] as $value) {
            $this->rejected($value, ImportValueKind::Integer);
        }

        // SQLite would keep it as a rounded floating point number.
        $this->assertStringContainsString('too large', $this->rejected('12345678901234567890', ImportValueKind::Integer, engine: DatabaseType::SQLite));
    }

    public function test_decimals_and_floats(): void
    {
        $this->assertSame('1.50', $this->convert('1.50', ImportValueKind::Decimal, 2));
        $this->assertSame('1.50', $this->convert('1.500', ImportValueKind::Decimal, 2));
        $this->assertSame('-0.10', $this->convert('-.10', ImportValueKind::Decimal, 2));
        $this->assertSame('1000', $this->convert('1e3', ImportValueKind::Decimal, 2));
        $this->assertSame('1', $this->convert(true, ImportValueKind::Decimal, 2));
        $this->assertSame('1.123456789', $this->convert('1.123456789', ImportValueKind::Decimal, null));
        $this->assertSame('“1.505” has more than 2 digits after the point.', $this->rejected('1.505', ImportValueKind::Decimal, 2));
        $this->rejected('1,5', ImportValueKind::Decimal, 2);
        $this->assertStringContainsString('15 digits', $this->rejected('1234567890.1234567', ImportValueKind::Decimal, null, DatabaseType::SQLite));
        $this->assertSame('123456789012345', $this->convert('123456789012345', ImportValueKind::Decimal, null, DatabaseType::SQLite));

        $this->assertSame('-1.5e-7', $this->convert('-1.5e-7', ImportValueKind::Float));
        $this->assertSame('2', $this->convert('2', ImportValueKind::Float));
        $this->assertSame('NaN', $this->convert('NaN', ImportValueKind::Float, engine: DatabaseType::PostgreSQL));
        $this->assertSame('-Infinity', $this->convert('-Infinity', ImportValueKind::Float, engine: DatabaseType::PostgreSQL));
        $this->assertSame('“NaN” is not a number.', $this->rejected('NaN', ImportValueKind::Float));
        $this->rejected('Infinity', ImportValueKind::Float, engine: DatabaseType::SQLite);
    }

    public function test_booleans(): void
    {
        foreach (['true', 'T', 'Yes', '1', 'TRUE', true] as $value) {
            $this->assertTrue($this->convert($value, ImportValueKind::Boolean), (string) json_encode($value));
        }

        foreach (['false', 'f', 'NO', '0', false] as $value) {
            $this->assertFalse($this->convert($value, ImportValueKind::Boolean), (string) json_encode($value));
        }

        $this->assertSame('“2” is not true or false.', $this->rejected('2', ImportValueKind::Boolean));
    }

    public function test_dates_in_another_order(): void
    {
        foreach (['29/02/2024', '29.02.2024', '29-2-2024'] as $value) {
            $this->assertSame('2024-02-29', $this->convert($value, ImportValueKind::Date, order: ImportDateOrder::Dmy), $value);
        }

        $this->rejected('30/02/2024', ImportValueKind::Date, order: ImportDateOrder::Dmy);
        $this->assertStringContainsString('day/month/year', $this->rejected('2024-02-29', ImportValueKind::Date, order: ImportDateOrder::Dmy));
        $this->rejected('29/02/2024 13:05', ImportValueKind::Date, order: ImportDateOrder::Dmy);
        $this->assertSame('2024-02-29 13:05:00', $this->convert('02/29/2024 13:05', ImportValueKind::DateTime, 0, order: ImportDateOrder::Mdy));
        $this->assertSame('2024-02-29 13:05:07.25', $this->convert('02/29/2024 13:05:07.25', ImportValueKind::DateTime, 3, order: ImportDateOrder::Mdy));
        $this->assertSame('2024-02-29 00:00:00', $this->convert('29/02/2024', ImportValueKind::DateTime, 0, order: ImportDateOrder::Dmy));
        $this->assertSame('13:05:00', $this->convert('13:05:00', ImportValueKind::Time, 0, order: ImportDateOrder::Dmy));
    }

    public function test_a_time_the_server_would_drop_from_a_date_is_a_bad_row(): void
    {
        foreach ([DatabaseType::MySQL, DatabaseType::MariaDB, DatabaseType::PostgreSQL] as $engine) {
            foreach (['2024-02-29 13:05', '2024-02-29T13:05:00', '2024-02-29 00:00:00'] as $value) {
                $this->assertStringContainsString('has a time', $this->rejected($value, ImportValueKind::Date, engine: $engine), $engine->value.' '.$value);
            }
        }
    }

    public function test_a_time_zone_the_column_cannot_keep_is_a_bad_row(): void
    {
        foreach (['2024-02-29T13:05:00+02:00', '2024-02-29 13:05:00Z', '2024-02-29 13:05:00-0530', '2024-02-29 13:05+02'] as $value) {
            $this->assertStringContainsString('time zone', $this->rejected($value, ImportValueKind::DateTime, 0, DatabaseType::PostgreSQL, type: 'timestamp without time zone'), $value);
            $this->assertStringContainsString('time zone', $this->rejected($value, ImportValueKind::DateTime, 0, DatabaseType::MariaDB, type: 'datetime'), $value);
            $this->assertStringContainsString('time zone', $this->rejected($value, ImportValueKind::DateTime, 0, DatabaseType::MySQL, type: 'timestamp'), $value);
        }

        $this->assertSame('2024-02-29T13:05:00+02:00', $this->convert('2024-02-29T13:05:00+02:00', ImportValueKind::DateTime, 0, DatabaseType::PostgreSQL, type: 'timestamp with time zone'));
        $this->assertSame('2024-02-29 13:05:00Z', $this->convert('2024-02-29 13:05:00Z', ImportValueKind::DateTime, 3, DatabaseType::PostgreSQL, type: 'timestamp(3) with time zone'));
    }

    public function test_iso_dates_go_to_the_server_unchanged_except_on_sqlite(): void
    {
        foreach ([DatabaseType::MySQL, DatabaseType::PostgreSQL] as $engine) {
            foreach (['2024-02-29', 'infinity', '2023-02-29', '0000-00-00'] as $value) {
                $this->assertSame($value, $this->convert($value, ImportValueKind::Date, engine: $engine));
            }

            $this->assertSame('2024-02-29T13:05:00', $this->convert('2024-02-29T13:05:00', ImportValueKind::DateTime, 0, $engine));
        }

        $this->assertSame('2024-02-29', $this->convert('2024-02-29', ImportValueKind::Date, engine: DatabaseType::SQLite));
        $this->assertSame('2024-02-29 13:05:00.123', $this->convert('2024-02-29 13:05:00.123', ImportValueKind::DateTime, engine: DatabaseType::SQLite));
        $this->assertSame('2460370.5', $this->convert('2460370.5', ImportValueKind::DateTime, engine: DatabaseType::SQLite));
        $this->rejected('2023-02-29', ImportValueKind::Date, engine: DatabaseType::SQLite);
        $this->rejected('29/02/2024', ImportValueKind::Date, engine: DatabaseType::SQLite);
        $this->rejected('25:00', ImportValueKind::Time, engine: DatabaseType::SQLite);
        $this->rejected(true, ImportValueKind::Date);
    }

    public function test_fractions_of_a_second_are_never_rounded(): void
    {
        $this->assertStringContainsString('digits of a second', $this->rejected('2024-02-29 13:05:00.500', ImportValueKind::DateTime, 0));
        $this->assertSame('2024-02-29 13:05:00', $this->convert('2024-02-29 13:05:00.000', ImportValueKind::DateTime, 0));
        $this->assertSame('2024-02-29 13:05:00.12+02', $this->convert('2024-02-29 13:05:00.120+02', ImportValueKind::DateTime, 2, DatabaseType::PostgreSQL, type: 'timestamp(2) with time zone'));
        $this->rejected('2024-02-29 13:05:00.1234', ImportValueKind::DateTime, 3, DatabaseType::PostgreSQL);
        $this->assertSame('13:05:00.1', $this->convert('13:05:00.1', ImportValueKind::Time, 1));
        $this->rejected('13:05:00.12', ImportValueKind::Time, 1);
    }

    public function test_bytes(): void
    {
        $this->assertEquals(new RawBytes("\xFF\x00"), $this->convert('0xFF00', ImportValueKind::Binary));
        $this->assertEquals(new RawBytes("\xAB"), $this->convert('0Xab', ImportValueKind::Binary));
        $this->assertEquals(new RawBytes(''), $this->convert('0x', ImportValueKind::Binary));
        $this->assertEquals(new RawBytes("\x01"), $this->convert(new RawBytes("\x01"), ImportValueKind::Binary));
        $this->rejected('0xF', ImportValueKind::Binary);
        $this->rejected('abc', ImportValueKind::Binary);
    }

    public function test_text(): void
    {
        $this->assertSame(' a ', $this->convert(' a ', ImportValueKind::Text));
        $this->assertSame('', $this->convert('', ImportValueKind::Text));
        $this->assertSame('é', $this->convert(new RawBytes('é'), ImportValueKind::Text));
        $this->assertSame('true', $this->convert(true, ImportValueKind::Text));
        $this->assertSame('x', $this->convert('x', ImportValueKind::Other));
        $this->rejected(new RawBytes("\xFF"), ImportValueKind::Text);

        $long = str_repeat('a', 100);
        $message = $this->rejected($long, ImportValueKind::Integer);
        $this->assertStringContainsString(str_repeat('a', 59).'…', $message);
        $this->assertStringNotContainsString(str_repeat('a', 61), $message);
    }

    public function test_sql_server_values_it_would_change_are_bad_rows(): void
    {
        $converter = new CellConverter(DatabaseType::SQLServer, ImportDateOrder::Iso);
        $latin = new ImportColumn('c', 'varchar(10)', ImportValueKind::Text, null, true, false, false, 'Latin1_General_CI_AS', 'CP1252');
        $old = new ImportColumn('c', 'datetime', ImportValueKind::DateTime, 3, true, false, false);
        $cash = new ImportColumn('c', 'money', ImportValueKind::Decimal, 4, true, false, false);

        $this->assertSame('café', $converter->convert('café', $latin));
        $this->assertSame('2024-02-29 10:00:00.997', $converter->convert('2024-02-29 10:00:00.997', $old));
        $this->assertSame('12.3456', $converter->convert('12.3456', $cash));

        foreach ([['漢字', $latin, 'collation Latin1_General_CI_AS'], ['2024-02-29 10:00:00.001', $old, 'rounded by a datetime column']] as [$value, $column, $reason]) {
            try {
                $converter->convert($value, $column);
                $this->fail('Expected '.$value.' to be a bad row.');
            } catch (ValueRejected $exception) {
                $this->assertStringContainsString($reason, $exception->getMessage());
            }
        }

        // Other engines keep these values as they are.
        $this->assertSame('漢字', (new CellConverter(DatabaseType::MySQL, ImportDateOrder::Iso))->convert('漢字', $latin));
    }

    public function test_null_stays_null(): void
    {
        foreach (ImportValueKind::cases() as $kind) {
            foreach ([DatabaseType::MySQL, DatabaseType::PostgreSQL, DatabaseType::SQLite] as $engine) {
                $this->assertNull($this->convert(null, $kind, 2, $engine, ImportDateOrder::Dmy));
            }
        }
    }
}
