<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers;

use App\Drivers\PostgreSQL\PostgreSqlDriver;
use App\Exceptions\Database\QueryExecutionException;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Drivers\AnswersMonitorQueries;

class PostgreSqlServerMonitorTest extends TestCase
{
    /**
     * @param  array<string, scalar|null>  $values
     * @return array<string, scalar|null>
     */
    private function row(array $values): array
    {
        return $values + ['pid' => 7, 'started' => '1700000000000000', 'usename' => 'app', 'client' => '10.0.0.4', 'datname' => 'shop', 'application_name' => '', 'state' => 'active', 'seconds' => 4, 'query' => 'SELECT 1', 'blocked_by' => '', 'backend_type' => 'client backend', 'own' => false];
    }

    public function test_hidden_queries_are_null_with_a_notice(): void
    {
        $driver = new class extends PostgreSqlDriver
        {
            use AnswersMonitorQueries;
        };
        $driver->answers = ['pg_stat_activity' => [$this->row([]), $this->row(['pid' => 8, 'state' => null, 'query' => '<insufficient privilege>'])]];

        $list = $driver->serverSessions();
        $this->assertStringContainsString('pg_read_all_stats', (string) $list->notice);
        $this->assertSame(['7:1700000000000000', 'SELECT 1', true], [$list->sessions[0]->id, $list->sessions[0]->query, $list->sessions[0]->active]);
        $this->assertSame([null, false, 'hidden'], [$list->sessions[1]->query, $list->sessions[1]->active, $list->sessions[1]->state]);
    }

    public function test_a_session_whose_start_is_hidden_cannot_be_stopped(): void
    {
        $driver = new class extends PostgreSqlDriver
        {
            use AnswersMonitorQueries;
        };
        $driver->answers = ['pg_stat_activity' => [$this->row(['started' => null, 'state' => null, 'query' => '<insufficient privilege>'])]];
        $id = $driver->serverSessions()->sessions[0]->id;

        foreach ([$driver->killSession(...), $driver->stopQuery(...)] as $action) {
            try {
                $action($id);
                $this->fail('Expected a refusal.');
            } catch (QueryExecutionException $exception) {
                $this->assertStringContainsString('pg_read_all_stats', $exception->getMessage());
            }
        }
    }

    public function test_background_processes_are_system_sessions(): void
    {
        $driver = new class extends PostgreSqlDriver
        {
            use AnswersMonitorQueries;
        };
        $driver->answers = ['pg_stat_activity' => [
            $this->row(['backend_type' => 'autovacuum launcher', 'state' => null, 'query' => '']),
            $this->row(['state' => 'idle in transaction', 'blocked_by' => '12,13']),
        ]];

        $list = $driver->serverSessions();
        $this->assertNull($list->notice);
        $this->assertSame([true, 'autovacuum launcher'], [$list->sessions[0]->system, $list->sessions[0]->state]);
        $this->assertSame([false, false, 'idle in transaction', ['12', '13']], [$list->sessions[1]->system, $list->sessions[1]->active, $list->sessions[1]->state, $list->sessions[1]->blockedBy]);
    }
}
