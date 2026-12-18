<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers;

use App\Drivers\SQLServer\SqlServerDriver;
use PDOException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Which SQL Server errors are bad rows (the import goes on without them) and which end
 * the import: a deadlock or a lock timeout says nothing about the row.
 */
final class SqlServerImportErrorsTest extends TestCase
{
    private static function rejects(string $state, int $code): bool
    {
        $exception = new PDOException('error');
        $exception->errorInfo = [$state, $code, 'error'];
        $method = new ReflectionMethod(SqlServerDriver::class, 'isRowRejection');

        return (bool) $method->invoke(new SqlServerDriver, $exception);
    }

    #[TestWith(['23000', 2627])] // primary key or unique constraint
    #[TestWith(['23000', 2601])] // unique index
    #[TestWith(['23000', 547])] // foreign key or check
    #[TestWith(['23000', 515])] // NULL into NOT NULL
    #[TestWith(['22001', 2628])] // string would be truncated
    #[TestWith(['22001', 8152])]
    #[TestWith(['22018', 245])] // conversion failed
    #[TestWith(['22007', 241])] // bad date
    #[TestWith(['22008', 242])] // date out of range
    #[TestWith(['22003', 8115])] // arithmetic overflow
    #[TestWith(['42000', 8114])] // error converting
    #[TestWith(['42000', 50000])] // RAISERROR / THROW of a trigger
    public function test_errors_of_the_values_are_bad_rows(string $state, int $code): void
    {
        $this->assertTrue(self::rejects($state, $code));
    }

    #[TestWith(['40001', 1205])] // deadlock victim
    #[TestWith(['HYT00', 1222])] // lock timeout
    #[TestWith(['HYT00', 0])] // query timeout
    #[TestWith(['08S01', 10054])] // connection lost
    #[TestWith(['42000', 229])] // permission denied
    #[TestWith(['42S02', 208])] // the table is gone
    public function test_errors_of_the_server_or_session_end_the_import(string $state, int $code): void
    {
        $this->assertFalse(self::rejects($state, $code));
    }
}
