<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers;

use App\Drivers\MySQL\MySqlDriver;
use App\Exceptions\Database\QueryExecutionException;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Drivers\AnswersMonitorQueries;

class MySqlServerMonitorTest extends TestCase
{
    /**
     * @return array<string, scalar|null>
     */
    private function row(int $id, string $user, string $command, ?string $info = null, int $time = 3): array
    {
        return ['id' => $id, 'user' => $user, 'host' => '10.0.0.4:5123', 'db' => 'shop', 'command' => $command, 'time' => $time, 'state' => '', 'info' => $info];
    }

    public function test_a_part_the_login_may_not_read_is_null_with_a_notice(): void
    {
        $driver = new class extends MySqlDriver
        {
            use AnswersMonitorQueries;
        };
        $driver->answers = [
            'PROCESSLIST' => [$this->row(7, 'app', 'Query', 'SELECT 1')],
            'USER_PRIVILEGES' => [['held' => 0]],
            'lock_waits' => new QueryExecutionException('Access denied; you need the PROCESS privilege'),
            'GLOBAL STATUS' => [['variable_name' => 'Uptime', 'value' => '60']],
            'max_connections' => new QueryExecutionException('Access denied'),
        ];

        $list = $driver->serverSessions();
        $this->assertStringContainsString('PROCESS', (string) $list->notice);
        $this->assertSame([], $list->sessions[0]->blockedBy);
        $this->assertSame(['7', 'SELECT 1', true, 'executing'], [$list->sessions[0]->id, $list->sessions[0]->query, $list->sessions[0]->active, $list->sessions[0]->state]);

        $status = $driver->serverStatus();
        $this->assertSame([60, null, null, null], [$status->uptimeSeconds, $status->connections, $status->maxConnections, $status->counter]);
    }

    public function test_server_threads_are_system_sessions(): void
    {
        $driver = new class extends MySqlDriver
        {
            use AnswersMonitorQueries;
        };
        $driver->answers = [
            'PROCESSLIST' => [
                $this->row(1, 'system user', 'Connect'),
                $this->row(2, 'event_scheduler', 'Daemon'),
                $this->row(3, 'repl', 'Binlog Dump'),
                $this->row(4, 'repl', 'Binlog Dump GTID'),
                $this->row(5, 'app', 'Sleep'),
            ],
            'USER_PRIVILEGES' => [['held' => 1]],
            'lock_waits' => [['waiting' => 5, 'blocking' => 9]],
        ];

        $list = $driver->serverSessions();
        $this->assertNull($list->notice);
        $this->assertSame([true, true, true, true, false], array_map(static fn ($s): bool => $s->system, $list->sessions));
        $this->assertSame([false, 'idle', ['9']], [$list->sessions[4]->active, $list->sessions[4]->state, $list->sessions[4]->blockedBy]);
    }
}
