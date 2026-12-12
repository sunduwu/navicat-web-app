<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Objects\RoutineParameter;
use App\Data\Database\Objects\RoutineRunResult;
use App\Data\Database\Query\QueryOptions;
use App\Enums\DatabaseType;
use App\Exceptions\Database\SchemaChangeRejectedException;

/**
 * Running procedures and functions with bound arguments (Phase 6B), shared by the
 * MariaDB and PostgreSQL driver tests. Used together with ObjectEditingIntegration.
 */
trait RoutineRunIntegration
{
    /**
     * Creates dbs_add(a, b) → a + b, dbs_echo(s) → s and
     * dbs_report(IN p_min, OUT p_count, INOUT p_tag).
     *
     * @return array{add: ObjectReference, echo: ObjectReference, report: ObjectReference}
     */
    abstract protected function routineFixtures(): array;

    /**
     * @param  list<?string>  $arguments
     */
    private function runIt(ObjectReference $routine, array $arguments, int $maxResultSets = 20): RoutineRunResult
    {
        return $this->objectEditor()->runRoutine($routine, $arguments, new QueryOptions(maxRows: 100, timeoutSeconds: 30), $maxResultSets, 100);
    }

    private static function cell(RoutineRunResult $result): ?string
    {
        $value = $result->resultSets[0]->rows[0][0] ?? null;

        return $value === null ? null : (is_scalar($value) ? (string) $value : 'non-scalar');
    }

    private function isMySqlFamily(): bool
    {
        return in_array($this->driver->type(), [DatabaseType::MySQL, DatabaseType::MariaDB], true);
    }

    public function test_parameters_are_read_in_order(): void
    {
        $parameters = $this->objectEditor()->routineParameters($this->routineFixtures()['report']);

        $this->assertSame(
            [[1, 'p_min', 'IN'], [2, 'p_count', 'OUT'], [3, 'p_tag', 'INOUT']],
            array_map(static fn (RoutineParameter $p): array => [$p->position, $p->name, $p->mode], $parameters),
        );
        $this->assertStringContainsStringIgnoringCase('int', $parameters[0]->type);
    }

    public function test_function_returns_its_value(): void
    {
        $result = $this->runIt($this->routineFixtures()['add'], ['2', '3']);

        $this->assertSame('5', self::cell($result));
        $this->assertSame([], $result->outValues);
    }

    public function test_procedure_returns_result_sets_and_out_values(): void
    {
        $report = $this->routineFixtures()['report'];
        $result = $this->runIt($report, ['2', 'x']);

        $this->assertSame(['p_count' => '2', 'p_tag' => 'x!'], $result->outValues);

        if ($this->isMySqlFamily()) {
            $this->assertCount(2, $result->resultSets);
            $this->assertSame(['2', '3'], array_map(static fn (array $row): string => is_scalar($row[0]) ? (string) $row[0] : '', $result->resultSets[0]->rows));
            $this->assertFalse($result->resultSetsOmitted);

            $limited = $this->runIt($report, ['2', 'x'], 1);
            $this->assertCount(1, $limited->resultSets);
            $this->assertTrue($limited->resultSetsOmitted);
        }
    }

    public function test_arguments_are_bound_not_interpolated(): void
    {
        $hostile = "'); DROP TABLE dbs_orders; --";
        $result = $this->runIt($this->routineFixtures()['echo'], [$hostile]);

        $this->assertSame($hostile, self::cell($result));
        $this->assertStringNotContainsString('DROP TABLE', $result->call);
        $this->assertSame(1, $this->firstInt($this->driver->executeQuery('SELECT COUNT(*) FROM dbs_orders')));
    }

    public function test_null_argument(): void
    {
        $this->assertNull(self::cell($this->runIt($this->routineFixtures()['echo'], [null])));
    }

    public function test_argument_count_must_match(): void
    {
        $this->expectException(SchemaChangeRejectedException::class);

        $this->runIt($this->routineFixtures()['add'], ['1']);
    }
}
