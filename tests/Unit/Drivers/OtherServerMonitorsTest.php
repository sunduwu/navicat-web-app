<?php

declare(strict_types=1);

namespace Tests\Unit\Drivers;

use App\Drivers\CockroachDB\CockroachDbDriver;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\UnsupportedFeatureException;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Drivers\AnswersMonitorQueries;
use Tests\Fixtures\Drivers\OracleMonitorWithAnswers;
use Tests\Fixtures\Drivers\SqlServerDriverWithAnswers;

class OtherServerMonitorsTest extends TestCase
{
    /** @var list<string> What reached PDO: statements, with their bound values. */
    private array $sent = [];

    /**
     * A PDO that records statements; prepared ones answer $found.
     */
    private function pdo(int $found = 1, ?PDOException $failure = null): PDO
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('exec')->willReturnCallback(function (string $sql) use ($failure): int {
            $this->sent[] = $sql;

            return $failure === null ? 0 : throw $failure;
        });
        $pdo->method('prepare')->willReturnCallback(function (string $sql) use ($found): PDOStatement {
            $statement = $this->createStub(PDOStatement::class);
            $statement->method('bindValue')->willReturnCallback(function (int|string $key, mixed $value) use ($sql): bool {
                $this->sent[] = $sql.' <- '.$value;

                return true;
            });
            $statement->method('execute')->willReturn(true);
            $statement->method('fetchColumn')->willReturn($found);

            return $statement;
        });

        return $pdo;
    }

    private function sqlServer(int $found = 1): SqlServerDriverWithAnswers
    {
        $driver = new SqlServerDriverWithAnswers;
        $driver->fake = $this->pdo($found);

        return $driver;
    }

    private function oracle(?PDOException $failure = null): OracleMonitorWithAnswers
    {
        $driver = new OracleMonitorWithAnswers;
        $driver->fake = $this->pdo(1, $failure);

        return $driver;
    }

    public function test_sql_server_offers_no_stop_query(): void
    {
        $driver = $this->sqlServer();
        $this->assertSame('SQL Server cannot stop one query. Kill the session instead.', $driver->stopQueryUnavailable());

        try {
            $driver->stopQuery('55:1700000000000');
            $this->fail('Expected a refusal.');
        } catch (UnsupportedFeatureException) {
            $this->assertSame([], $this->sent);
        }
    }

    public function test_sql_server_kill_matches_the_login_time(): void
    {
        $this->assertFalse($this->sqlServer(0)->killSession('55:1700000000000'));
        $this->assertCount(2, $this->sent);
        $this->assertStringEndsWith('<- 1700000000000', $this->sent[1]);

        $this->sent = [];
        $this->assertTrue($this->sqlServer()->killSession('55:1700000000000'));
        $this->assertSame('KILL 55', $this->sent[2]);
    }

    public function test_sql_server_without_view_server_state_has_a_notice(): void
    {
        $driver = $this->sqlServer();
        $row = ['number' => 55, 'started' => '1700000000000', 'login_name' => 'app', 'host' => 'web1', 'db' => 'shop', 'program_name' => 'php', 'status' => 'sleeping', 'running' => 0, 'seconds' => 9, 'blocked_by' => null, 'query' => 'SELECT 1', 'is_user_process' => 1, 'own' => 1];
        $driver->answers = [
            'HAS_PERMS_BY_NAME' => [['held' => 0]],
            'dm_exec_sessions' => [$row, $row],
        ];

        $list = $driver->serverSessions();
        $this->assertStringContainsString('VIEW SERVER STATE', (string) $list->notice);
        $this->assertCount(1, $list->sessions);
        $this->assertSame(['55:1700000000000', '55', false, 'idle', true, false], [$list->sessions[0]->id, $list->sessions[0]->number, $list->sessions[0]->active, $list->sessions[0]->state, $list->sessions[0]->own, $list->sessions[0]->system]);
        $this->assertStringNotContainsString('dm_exec_sql_text', implode("\n", $driver->asked));

        $status = $driver->serverStatus();
        $this->assertStringContainsString('VIEW SERVER STATE', (string) $status->notice);
        $this->assertSame([null, null], [$status->connections, $status->counter]);
    }

    public function test_cockroachdb_cancels_the_session_by_its_id(): void
    {
        $driver = new class extends CockroachDbDriver
        {
            use AnswersMonitorQueries;

            public PDO $fake;

            protected function pdo(): PDO
            {
                return $this->fake;
            }
        };
        $driver->fake = $this->pdo(1);
        $id = str_repeat('ab', 16);

        $this->assertTrue($driver->killSession('crdb:'.$id));
        $this->assertSame('CANCEL SESSION IF EXISTS ? <- '.$id, $this->sent[1]);

        $this->sent = [];
        $driver->fake = $this->pdo(0);
        $this->assertFalse($driver->killSession('crdb:'.$id));
        $this->assertCount(1, $this->sent);

        $this->expectException(QueryExecutionException::class);
        $driver->killSession("crdb:' OR 1=1");
    }

    public function test_cockroachdb_sessions_and_a_refused_status(): void
    {
        $driver = new class extends CockroachDbDriver
        {
            use AnswersMonitorQueries;
        };
        $id = str_repeat('cd', 16);
        $driver->answers = [
            'is_admin' => [['held' => false]],
            'CLUSTER SESSIONS' => [['session_id' => $id, 'user_name' => 'app', 'client_address' => '10.0.0.4:9', 'application_name' => 'php', 'active_queries' => '', 'last_active_query' => 'SELECT 1', 'seconds' => null]],
            'node_metrics' => new QueryExecutionException('only users with the VIEWCLUSTERMETADATA privilege'),
        ];

        $list = $driver->serverSessions();
        $this->assertStringContainsString('VIEWACTIVITY', (string) $list->notice);
        $this->assertSame(['crdb:'.$id, false, 'idle', 'SELECT 1'], [$list->sessions[0]->id, $list->sessions[0]->active, $list->sessions[0]->state, $list->sessions[0]->query]);

        $status = $driver->serverStatus();
        $this->assertSame([null, null, 'queries/s'], [$status->uptimeSeconds, $status->counter, $status->counterLabel]);
        $this->assertNotNull($status->notice);
    }

    public function test_oracle_kills_with_sid_and_serial(): void
    {
        $this->assertTrue($this->oracle()->killSession('12,345'));
        $this->assertSame(["ALTER SYSTEM KILL SESSION '12,345' IMMEDIATE"], $this->sent);

        // Marked for kill (ORA-00031): it is ending; gone (ORA-00030) is false.
        $this->assertTrue($this->oracle(new PDOException('ORA-00031: session marked for kill'))->killSession('12,345'));
        $this->assertFalse($this->oracle(new PDOException('ORA-00030: User session ID does not exist.'))->killSession('12,345'));
    }

    public function test_oracle_without_cancel_gives_the_reason(): void
    {
        $this->assertSame('Stop Query needs Oracle 18c or later and the ALTER SYSTEM privilege.', $this->oracle()->stopQueryUnavailable());
    }

    public function test_oracle_without_v_session_gives_a_notice(): void
    {
        $driver = $this->oracle();
        $driver->answers = ['v$session' => new QueryExecutionException('ORA-00942: table or view does not exist')];

        $list = $driver->serverSessions();
        $this->assertSame([], $list->sessions);
        $this->assertSame('This login may not read V$SESSION. It needs the SELECT_CATALOG_ROLE role.', $list->notice);
    }

    public function test_oracle_sessions(): void
    {
        $driver = $this->oracle();
        $row = ['sid' => 12, 'serial' => 345, 'username' => 'APP', 'machine' => 'web1', 'schemaname' => 'APP', 'program' => 'php', 'status' => 'ACTIVE', 'type' => 'USER', 'seconds' => 7, 'blocked_by' => 30, 'query' => 'SELECT 1 FROM dual', 'own' => 0, 'event' => 'enq: TX'];
        $driver->answers = ['v$session' => [$row, ['sid' => 1, 'serial' => 1, 'username' => null, 'type' => 'BACKGROUND', 'blocked_by' => null, 'query' => null, 'own' => 1] + $row]];

        [$first, $second] = $driver->serverSessions()->sessions;
        $this->assertSame(['12,345', '12', true, ['30'], false, false], [$first->id, $first->number, $first->active, $first->blockedBy, $first->system, $first->own]);
        $this->assertSame([true, true, []], [$second->system, $second->own, $second->blockedBy]);
    }
}
