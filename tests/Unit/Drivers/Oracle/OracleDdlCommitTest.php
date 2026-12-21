<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers\Oracle;

use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\QueryResult;
use App\Drivers\Oracle\OracleDriver;
use App\Exceptions\Database\QueryExecutionException;
use PHPUnit\Framework\TestCase;

/**
 * Oracle commits pending changes before any DDL, also when the DDL then fails: the
 * driver asks the server whether a transaction was open before and is gone after.
 */
final class OracleDdlCommitTest extends TestCase
{
    /**
     * @param  list<bool>  $open  Answers of inTransaction(), in order.
     */
    private static function driver(array $open, ?QueryExecutionException $failure = null): OracleDriver
    {
        return new class($open, $failure) extends OracleDriver
        {
            /** @param list<bool> $open */
            public function __construct(private array $open, private readonly ?QueryExecutionException $failure)
            {
                parent::__construct();
            }

            public function inTransaction(): bool
            {
                return array_shift($this->open) ?? false;
            }

            protected function runStatement(string $sql, array $bindings, QueryOptions $options): QueryResult
            {
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return new QueryResult([], [], 1.0, 0);
            }
        };
    }

    public function test_a_ddl_after_pending_changes_says_it_committed_them(): void
    {
        $result = self::driver([true, false])->executeQuery('CREATE TABLE t (a NUMBER)', [], new QueryOptions);

        $this->assertSame([OracleDriver::DDL_COMMITTED_NOTE], $result->messages);
    }

    public function test_a_ddl_without_pending_changes_says_nothing(): void
    {
        $this->assertSame([], self::driver([false, false])->executeQuery('DROP TABLE t', [], new QueryOptions)->messages);
    }

    public function test_a_failed_ddl_still_says_it_committed_the_pending_changes(): void
    {
        $driver = self::driver([true, false], new QueryExecutionException('ORA-00955: name is already used by an existing object', engineCode: '955'));

        try {
            $driver->executeQuery('CREATE TABLE emp (x NUMBER)', [], new QueryOptions);
            $this->fail('The DDL failure was lost.');
        } catch (QueryExecutionException $exception) {
            $this->assertSame("ORA-00955: name is already used by an existing object\n".OracleDriver::DDL_COMMITTED_NOTE, $exception->getMessage());
            $this->assertSame('955', $exception->engineCode);
        }
    }

    public function test_dml_does_not_ask_the_server(): void
    {
        // An inTransaction() call here would take the only answer and fail the next assertion.
        $driver = self::driver([true]);
        $driver->executeQuery('UPDATE t SET a = 1', [], new QueryOptions);

        $this->assertTrue($driver->inTransaction());
    }
}
