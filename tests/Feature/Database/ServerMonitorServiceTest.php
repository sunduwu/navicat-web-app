<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Data\Database\Monitor\ServerSession;
use App\Data\Database\Monitor\ServerStatus;
use App\Data\Database\Monitor\ServerValue;
use App\Data\Database\Monitor\VariableList;
use App\Exceptions\Database\MonitorActionRejectedException;
use App\Exceptions\Database\NotConnectedException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\UnsupportedFeatureException;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Database\ServerMonitorService;
use Closure;
use Tests\Fixtures\Drivers\FakeDriver;

class ServerMonitorServiceTest extends MonitorTestCase
{
    private function monitor(): ServerMonitorService
    {
        return $this->app->make(ServerMonitorService::class);
    }

    private function fingerprint(string $id): string
    {
        return $this->row($id)['fingerprint'];
    }

    private function identity(string $id): string
    {
        return $this->row($id)['identity'];
    }

    /**
     * @return array{session: ServerSession, fingerprint: string, identity: string}
     */
    private function row(string $id): array
    {
        foreach ($this->monitor()->sessions($this->user, $this->profile)['sessions'] as $row) {
            if ($row['session']->id === $id) {
                return $row;
            }
        }

        $this->fail("No session {$id}.");
    }

    private function assertRejected(string $code, Closure $action): void
    {
        try {
            $action();
        } catch (MonitorActionRejectedException $exception) {
            $this->assertSame($code, $exception->errorCode());

            return;
        }

        $this->fail("Expected {$code}.");
    }

    public function test_the_profile_must_be_connected(): void
    {
        $this->expectException(NotConnectedException::class);
        $this->monitor()->sessions(User::factory()->create(), $this->profile);
    }

    public function test_an_engine_without_monitoring_is_refused(): void
    {
        FakeDriver::$monitors = false;
        $this->expectException(UnsupportedFeatureException::class);
        $this->monitor()->sessions($this->user, $this->profile);
    }

    public function test_sessions_are_masked_sorted_and_capped(): void
    {
        $idle = array_map(fn (int $n): ServerSession => $this->serverSession((string) (1000 + $n), null, false, $n), range(1, 998));
        $this->sessions(...[...$idle, $this->serverSession('1', 'SELECT 1', true, 3), $this->serverSession('2', "ALTER ROLE bob PASSWORD 'hunter2'", true, 90), $this->serverSession('3', 'SELECT 3', true, null)]);

        $list = $this->monitor()->sessions($this->user, $this->profile);
        $ids = array_map(static fn (array $row): string => $row['session']->id, $list['sessions']);

        $this->assertCount(1000, $ids);
        $this->assertTrue($list['truncated']);
        $this->assertSame(['2', '1', '3', '1998'], array_slice($ids, 0, 4));
        $this->assertSame('ALTER ROLE bob PASSWORD ********', $list['sessions'][0]['session']->query);
        $this->assertNull($list['stopUnavailable']);
    }

    public function test_variables_and_status_values_are_masked(): void
    {
        FakeDriver::$variables = new VariableList([new ServerValue('primary_conninfo', 'password=hunter2'), new ServerValue('port', '5432')]);
        FakeDriver::$status = new ServerStatus('8.0', 10, 1, 100, 5.0, 'queries/s', [new ServerValue('x_token', 'hunter2')]);

        $this->assertSame(['********', '5432'], array_map(static fn (ServerValue $v): ?string => $v->value, $this->monitor()->variables($this->user, $this->profile)->variables));
        $this->assertSame('********', $this->monitor()->status($this->user, $this->profile)->values[0]->value);
    }

    public function test_stop_sends_the_session_id_to_the_driver_and_is_audited(): void
    {
        $this->sessions($this->serverSession('812', "UPDATE orders SET note = 'private'"));
        $this->monitor()->stopQuery($this->user, $this->profile, '812', $this->fingerprint('812'));

        $this->assertSame(['812'], FakeDriver::$stopped);
        $this->assertSame([], FakeDriver::$killed);
        $entry = AuditLog::query()->where('action', 'server.query_stopped')->sole();
        $this->assertSame($this->profile->id, $entry->connection_profile_id);
        $this->assertEquals(['session' => '812', 'session_user' => 'app', 'database' => 'shop', 'accepted' => true], $entry->context);
        $this->assertStringNotContainsString('private', (string) json_encode($entry->getAttributes()));
    }

    public function test_kill_is_audited(): void
    {
        $this->sessions($this->serverSession('812', null, false));
        $this->monitor()->kill($this->user, $this->profile, '812', $this->identity('812'));

        $this->assertSame(['812'], FakeDriver::$killed);
        $this->assertEquals(['session' => '812', 'session_user' => 'app', 'database' => 'shop', 'accepted' => true], AuditLog::query()->where('action', 'server.session_killed')->sole()->context);
    }

    public function test_a_kill_the_server_refuses_is_audited_as_not_accepted(): void
    {
        $this->sessions($this->serverSession('812'));
        FakeDriver::$monitorActionFailure = new QueryExecutionException('You are not owner of thread 812');

        try {
            $this->monitor()->kill($this->user, $this->profile, '812', $this->identity('812'));
            $this->fail('Expected the server\'s refusal.');
        } catch (QueryExecutionException $exception) {
            $this->assertStringContainsString('not owner', $exception->getMessage());
        }
        $this->assertFalse(AuditLog::query()->where('action', 'server.session_killed')->sole()->context['accepted']);
    }

    public function test_stop_is_refused_when_the_query_changed(): void
    {
        $this->sessions($this->serverSession('812', 'SELECT 1'));
        $seen = $this->fingerprint('812');
        $this->sessions($this->serverSession('812', 'SELECT 2'));

        $this->assertRejected('query_changed', fn () => $this->monitor()->stopQuery($this->user, $this->profile, '812', $seen));
        $this->assertSame([], FakeDriver::$stopped);
    }

    public function test_stop_is_refused_for_an_idle_session(): void
    {
        $this->sessions($this->serverSession('812', 'SELECT 1', false));
        $this->assertRejected('nothing_running', fn () => $this->monitor()->stopQuery($this->user, $this->profile, '812', $this->fingerprint('812')));
        $this->assertSame([], FakeDriver::$stopped);
    }

    public function test_a_session_that_ended_is_reported_and_nothing_is_killed(): void
    {
        $this->sessions($this->serverSession('812'));
        $this->assertRejected('session_gone', fn () => $this->monitor()->kill($this->user, $this->profile, '813', 'x'));
        $this->assertRejected('session_gone', fn () => $this->monitor()->stopQuery($this->user, $this->profile, '813', 'x'));
        $this->assertSame([], [...FakeDriver::$killed, ...FakeDriver::$stopped]);

        FakeDriver::$monitorActionResult = false;
        $this->assertRejected('session_gone', fn () => $this->monitor()->kill($this->user, $this->profile, '812', $this->identity('812')));
        $this->assertFalse(AuditLog::query()->where('action', 'server.session_killed')->sole()->context['accepted']);
    }

    public function test_another_session_with_the_same_number_is_never_hit(): void
    {
        // Numbers start again when the server restarts.
        $this->sessions($this->serverSession('812', host: '10.0.0.4:5000'));
        [$identity, $fingerprint] = [$this->identity('812'), $this->fingerprint('812')];
        $this->sessions($this->serverSession('812', host: '10.0.0.4:6000'));

        $this->assertRejected('session_gone', fn () => $this->monitor()->kill($this->user, $this->profile, '812', $identity));
        $this->assertRejected('query_changed', fn () => $this->monitor()->stopQuery($this->user, $this->profile, '812', $fingerprint));
        $this->assertSame([], [...FakeDriver::$killed, ...FakeDriver::$stopped]);
    }

    public function test_sessions_of_the_server_itself_come_last(): void
    {
        $this->sessions($this->serverSession('1', seconds: 9999, system: true), $this->serverSession('2', null, false), $this->serverSession('3'));
        $this->assertSame(['3', '2', '1'], array_map(static fn (array $row): string => $row['session']->id, $this->monitor()->sessions($this->user, $this->profile)['sessions']));
    }

    public function test_system_sessions_and_the_monitors_own_are_protected(): void
    {
        $this->sessions($this->serverSession('1', system: true), $this->serverSession('2', own: true));

        foreach (['1', '2'] as $id) {
            $this->assertRejected('session_protected', fn () => $this->monitor()->kill($this->user, $this->profile, $id, $this->identity($id)));
            $this->assertRejected('session_protected', fn () => $this->monitor()->stopQuery($this->user, $this->profile, $id, $this->fingerprint($id)));
        }
        $this->assertSame([], [...FakeDriver::$killed, ...FakeDriver::$stopped]);
    }

    public function test_the_fingerprint_does_not_reveal_the_query(): void
    {
        $this->sessions($this->serverSession('812', 'SELECT 1'));
        $this->assertNotSame(hash('sha256', 'SELECT 1'), $this->fingerprint('812'));
        $this->assertSame(64, strlen($this->fingerprint('812')));
    }
}
