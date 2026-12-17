<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Drivers\MariaDB\MariaDbDriver;
use App\Drivers\MySQL\MySqlDriver;
use App\Drivers\Pdo\AbstractPdoDriver;
use App\Drivers\PostgreSQL\PostgreSqlDriver;
use App\Drivers\SQLite\SqliteDriver;
use App\Enums\ImportValueKind;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Which errors of an import come from the data (a bad row) and which from the server.
 */
class RowRejectionTest extends TestCase
{
    private static function rejects(AbstractPdoDriver $driver, string $state, int|string $code): bool
    {
        $exception = new PDOException('error');
        $exception->errorInfo = [$state, $code, 'error'];

        return (bool) (new ReflectionMethod($driver, 'isRowRejection'))->invoke($driver, $exception);
    }

    /**
     * @return array<string, array{\Closure(): AbstractPdoDriver, string, int, bool}>
     */
    public static function errors(): array
    {
        $mysql = static fn (): AbstractPdoDriver => new MySqlDriver;
        $pgsql = static fn (): AbstractPdoDriver => new PostgreSqlDriver;
        $sqlite = static fn (): AbstractPdoDriver => new SqliteDriver;

        return [
            'mysql duplicate' => [$mysql, '23000', 1062, true],
            'mysql missing parent' => [$mysql, '23000', 1452, true],
            'mysql too long' => [$mysql, '22001', 1406, true],
            'mysql bad date' => [$mysql, '22007', 1292, true],
            'mysql no default' => [$mysql, 'HY000', 1364, true],
            'mysql signal' => [$mysql, '45000', 1644, true],
            'mysql lock wait' => [$mysql, 'HY000', 1205, false],
            'mysql deadlock' => [$mysql, '40001', 1213, false],
            'mysql statement time' => [$mysql, '70100', 1969, false],
            'mysql gone away' => [$mysql, 'HY000', 2006, false],
            'mysql no privilege' => [$mysql, '42000', 1142, false],
            'mysql disk full' => [$mysql, 'HY000', 1114, false],
            'pgsql duplicate' => [$pgsql, '23505', 7, true],
            'pgsql bad text' => [$pgsql, '22P02', 7, true],
            'pgsql row twice' => [$pgsql, '21000', 7, true],
            'pgsql raise' => [$pgsql, 'P0001', 7, true],
            'pgsql deadlock' => [$pgsql, '40P01', 7, false],
            'pgsql lock' => [$pgsql, '55P03', 7, false],
            'pgsql timeout' => [$pgsql, '57014', 7, false],
            'pgsql no privilege' => [$pgsql, '42501', 7, false],
            'pgsql disk full' => [$pgsql, '53100', 7, false],
            'sqlite constraint' => [$sqlite, '23000', 19, true],
            'sqlite extended constraint' => [$sqlite, '23000', 2067, true],
            'sqlite too big' => [$sqlite, 'HY000', 18, true],
            'sqlite mismatch' => [$sqlite, 'HY000', 20, true],
            'sqlite busy' => [$sqlite, 'HY000', 5, false],
            'sqlite full' => [$sqlite, 'HY000', 13, false],
        ];
    }

    /**
     * @param  \Closure(): AbstractPdoDriver  $driver
     */
    #[DataProvider('errors')]
    public function test_errors(\Closure $driver, string $state, int $code, bool $rejected): void
    {
        $this->assertSame($rejected, self::rejects($driver(), $state, $code));
    }

    public function test_value_kinds(): void
    {
        $kind = static fn (AbstractPdoDriver $driver, string $type): ImportValueKind => (new ReflectionMethod($driver, 'importValueKind'))->invoke($driver, $type);

        foreach (['int(11) unsigned' => ImportValueKind::Integer, 'decimal(10,2)' => ImportValueKind::Decimal, 'double precision' => ImportValueKind::Float,
            'datetime(6)' => ImportValueKind::DateTime, 'time' => ImportValueKind::Time, 'varbinary(16)' => ImportValueKind::Binary,
            "enum('a','b')" => ImportValueKind::Text, 'json' => ImportValueKind::Text, 'point' => ImportValueKind::Other, 'bit(1)' => ImportValueKind::Other] as $type => $expected) {
            $this->assertSame($expected, $kind(new MariaDbDriver, $type), $type);
        }

        foreach (['timestamp(3) with time zone' => ImportValueKind::DateTime, 'character varying(20)' => ImportValueKind::Text, 'numeric' => ImportValueKind::Decimal,
            'integer[]' => ImportValueKind::Other, 'interval' => ImportValueKind::Other, 'time without time zone' => ImportValueKind::Time, 'bytea' => ImportValueKind::Binary] as $type => $expected) {
            $this->assertSame($expected, $kind(new PostgreSqlDriver, $type), $type);
        }

        foreach (['' => ImportValueKind::Other, 'UNSIGNED BIG INT' => ImportValueKind::Integer, 'DATETIME' => ImportValueKind::DateTime, 'DATE' => ImportValueKind::Date,
            'NVARCHAR(20)' => ImportValueKind::Text, 'DOUBLE' => ImportValueKind::Float, 'DECIMAL(10,5)' => ImportValueKind::Decimal, 'BOOLEAN' => ImportValueKind::Boolean,
            'BLOB' => ImportValueKind::Binary, 'NUMERIC' => ImportValueKind::Decimal] as $type => $expected) {
            $this->assertSame($expected, $kind(new SqliteDriver, (string) $type), (string) $type);
        }
    }
}
