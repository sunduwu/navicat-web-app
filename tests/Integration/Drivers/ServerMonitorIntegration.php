<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Contracts\Database\ServerMonitorInterface;
use App\Data\Database\Monitor\ServerSession;
use App\Exceptions\Database\QueryExecutionException;
use Closure;

/**
 * The server monitor against a real server (Phase 9C). It only ever stops or kills the
 * child process this test starts.
 */
trait ServerMonitorIntegration
{
    private function monitor(): ServerMonitorInterface
    {
        $this->assertInstanceOf(ServerMonitorInterface::class, $this->driver);

        return $this->driver;
    }

    private function monitoredSession(string $id): ?ServerSession
    {
        foreach ($this->monitor()->serverSessions()->sessions as $session) {
            if ($session->id === $id) {
                return $session;
            }
        }

        return null;
    }

    /**
     * Runs $test with the session id of a child process that runs the slow statement;
     * $test returns, then the child's outcome line is returned.
     *
     * @param  Closure(string): void  $test
     */
    private function withVictim(Closure $test): string
    {
        $config = $this->config();
        $environment = getenv() + [
            'IT_DRIVER_CLASS' => $this->makeDriver()::class,
            'IT_TYPE' => $config->type->value,
            'IT_HOST' => (string) $config->host,
            'IT_PORT' => (string) $config->port,
            'IT_USERNAME' => (string) $config->username,
            'IT_PASSWORD' => $this->env($this->envPrefix().'_PASSWORD') ?? '',
            'IT_DATABASE' => (string) $config->database,
            'IT_SLOW_SQL' => $this->cancellableSlowStatement(),
        ];
        $process = proc_open(
            [PHP_BINARY, ...$this->childPhpArguments(), base_path('tests/Fixtures/Drivers/cancellation-child.php')],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment,
        );
        $this->assertIsResource($process);

        try {
            $id = '';
            for ($line = 0; $line < 5 && preg_match($this->sessionIdPattern(), $id) !== 1; $line++) {
                $id = trim((string) fgets($pipes[1]));
            }
            $this->assertMatchesRegularExpression($this->sessionIdPattern(), $id);

            for ($try = 0; $try < 40 && ($this->monitoredSession($id)->active ?? false) === false; $try++) {
                usleep(100_000);
            }
            $test($id);

            return trim((string) stream_get_contents($pipes[1]));
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    }

    public function test_monitor_lists_this_session_as_its_own(): void
    {
        $own = array_values(array_filter($this->monitor()->serverSessions()->sessions, static fn (ServerSession $s): bool => $s->own));

        $this->assertCount(1, $own);
        $this->assertSame($this->driver->sessionId(), $own[0]->id);
    }

    public function test_monitor_shows_and_stops_a_running_query(): void
    {
        if (($reason = $this->monitor()->stopQueryUnavailable()) !== null) {
            $this->markTestSkipped($reason);
        }

        $started = 0.0;
        $outcome = $this->withVictim(function (string $id) use (&$started): void {
            $session = $this->monitoredSession($id);
            $this->assertNotNull($session);
            $this->assertTrue($session->active);
            $this->assertFalse($session->system || $session->own);
            $this->assertNotNull($session->query);
            $this->assertStringContainsString($this->monitoredQueryText(), $session->query);
            $this->assertNotNull($session->user);

            $started = microtime(true);
            $this->assertTrue($this->monitor()->stopQuery($id));
        });

        $this->assertStringStartsWith('error:', $outcome);
        $this->assertLessThan(3.0, microtime(true) - $started);
    }

    public function test_monitor_kills_a_session(): void
    {
        $outcome = $this->withVictim(function (string $id): void {
            $this->assertTrue($this->monitor()->killSession($id));

            for ($try = 0; $try < 50 && $this->monitoredSession($id) !== null; $try++) {
                usleep(100_000);
            }
            $this->assertNull($this->monitoredSession($id));
        });

        $this->assertStringNotContainsString('finished', $outcome);
    }

    public function test_monitor_reads_status_and_variables(): void
    {
        $first = $this->monitor()->serverStatus();
        $second = $this->monitor()->serverStatus();

        $this->assertNotNull($first->version);
        $this->assertNotNull($first->uptimeSeconds);
        $this->assertGreaterThan(0, $first->connections);
        $this->assertNotNull($first->counter);
        $this->assertGreaterThanOrEqual($first->counter, $second->counter);
        $this->assertNotSame([], $first->values);
        $this->assertNotSame([], $this->monitor()->serverVariables()->variables);
    }

    /** Part of what the server reports while the slow statement runs. */
    protected function monitoredQueryText(): string
    {
        return substr($this->cancellableSlowStatement(), 0, 20);
    }

    /** A well-formed session id that no session has. */
    abstract protected function unknownSessionId(): string;

    public function test_an_unknown_session_is_not_stopped(): void
    {
        if ($this->monitor()->stopQueryUnavailable() === null) {
            $this->assertFalse($this->monitor()->stopQuery($this->unknownSessionId()));
        }
        $this->assertFalse($this->monitor()->killSession($this->unknownSessionId()));

        $this->expectException(QueryExecutionException::class);
        $this->monitor()->killSession('1; DROP TABLE x');
    }
}
