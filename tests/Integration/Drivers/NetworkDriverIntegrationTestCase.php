<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\SslConfig;
use App\Enums\SslMode;
use App\Exceptions\Database\AuthenticationFailedException;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\ConnectionTimeoutException;
use App\Exceptions\Database\DatabaseConnectionException;

/**
 * Failure-mode tests for server engines (everything except SQLite), run against the
 * real server: wrong password, unknown database, closed port, unresolvable host and an
 * unroutable address that never answers.
 */
abstract class NetworkDriverIntegrationTestCase extends DriverIntegrationTestCase
{
    /**
     * Prefix of the .env.testing keys, e.g. "DB_IT_MARIADB".
     */
    abstract protected function envPrefix(): string;

    abstract protected function requiredExtension(): string;

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function serverConfig(?string $database, array $overrides = []): ConnectionConfig
    {
        if (! extension_loaded($this->requiredExtension())) {
            $this->markTestSkipped(sprintf('PHP extension %s is not loaded (run with -d extension=%s).', $this->requiredExtension(), $this->requiredExtension()));
        }

        $prefix = $this->envPrefix();
        $host = $this->env($prefix.'_HOST');
        $username = $this->env($prefix.'_USERNAME');

        if ($host === null || $host === '' || $username === null || $username === '') {
            $this->markTestSkipped(sprintf('%s_HOST / %s_USERNAME are not set in .env.testing.', $prefix, $prefix));
        }

        $type = $this->makeDriver()->type();
        $port = $overrides['port'] ?? (int) ($this->env($prefix.'_PORT') ?: $type->defaultPort());
        $timeout = $overrides['connectTimeoutSeconds'] ?? 5;
        $database = array_key_exists('database', $overrides) ? $overrides['database'] : $database;

        return new ConnectionConfig(
            id: is_string($overrides['id'] ?? null) ? $overrides['id'] : 'profile:it',
            type: $type,
            host: is_string($overrides['host'] ?? null) ? $overrides['host'] : $host,
            port: is_int($port) ? $port : null,
            username: is_string($overrides['username'] ?? null) ? $overrides['username'] : $username,
            password: is_string($overrides['password'] ?? null) ? $overrides['password'] : ($this->env($prefix.'_PASSWORD') ?? ''),
            database: is_string($database) ? $database : null,
            connectTimeoutSeconds: is_int($timeout) ? $timeout : 5,
            queryTimeoutSeconds: 10,
            ssl: ($overrides['ssl'] ?? null) instanceof SslMode ? new SslConfig($overrides['ssl']) : null,
        );
    }

    /**
     * php.exe arguments that load this driver's extension in a child process.
     *
     * @return list<string>
     */
    protected function childPhpArguments(): array
    {
        return $this->requiredExtension() === 'pdo_pgsql' ? ['-d', 'extension=pdo_pgsql'] : [];
    }

    /** What sessionId() returns on this engine. */
    protected function sessionIdPattern(): string
    {
        return '/^\d+(:\d+)?$/';
    }

    /** A statement that runs for several seconds and that the engine can interrupt. */
    protected function cancellableSlowStatement(): string
    {
        return $this->slowStatement();
    }

    public function test_a_running_statement_is_cancelled_from_another_connection(): void
    {
        $config = $this->config();
        $prefix = $this->envPrefix();
        $command = [PHP_BINARY, ...$this->childPhpArguments()];

        // Credentials travel in the child's environment, never on its command line.
        $environment = getenv() + [
            'IT_DRIVER_CLASS' => $this->makeDriver()::class,
            'IT_TYPE' => $config->type->value,
            'IT_HOST' => (string) $config->host,
            'IT_PORT' => (string) $config->port,
            'IT_USERNAME' => (string) $config->username,
            'IT_PASSWORD' => $this->env($prefix.'_PASSWORD') ?? '',
            'IT_DATABASE' => (string) $config->database,
            'IT_SLOW_SQL' => $this->cancellableSlowStatement(),
        ];
        $process = proc_open(
            [...$command, base_path('tests/Fixtures/Drivers/cancellation-child.php')],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment,
        );
        $this->assertIsResource($process);

        try {
            $sessionId = '';

            for ($line = 0; $line < 5 && preg_match($this->sessionIdPattern(), $sessionId) !== 1; $line++) {
                $sessionId = trim((string) fgets($pipes[1]));
            }

            $this->assertMatchesRegularExpression($this->sessionIdPattern(), $sessionId, 'The child reports its session id.');
            usleep(800_000); // let the slow statement start

            $started = microtime(true);
            $this->assertTrue($this->driver->cancelSession($sessionId));
            $outcome = trim((string) stream_get_contents($pipes[1]));

            $this->assertStringStartsWith('error:', $outcome, 'The slow statement was interrupted.');
            $this->assertLessThan(3.0, microtime(true) - $started);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }

        $this->assertSame(1, $this->firstInt($this->driver->executeQuery('SELECT 1')), 'The cancelling connection stays usable.');
    }

    public function test_session_ids_are_reported(): void
    {
        $id = $this->driver->sessionId();

        $this->assertNotNull($id);
        $this->assertMatchesRegularExpression($this->sessionIdPattern(), $id);
        $this->assertSame($id, $this->driver->sessionId(), 'Stable for one connection.');
    }

    public function test_wrong_password_is_an_authentication_error(): void
    {
        $driver = $this->makeDriver();

        try {
            $driver->connect($this->config(['password' => 'definitely-wrong-'.bin2hex(random_bytes(4))]));
            $this->fail('Expected authentication to fail.');
        } catch (AuthenticationFailedException $exception) {
            $this->assertSame('authentication_failed', $exception->errorCode());
            $this->assertStringNotContainsString('definitely-wrong', $exception->getMessage());
            $this->assertFalse($driver->isConnected());
        }
    }

    public function test_unknown_user_is_an_authentication_error(): void
    {
        $this->expectException(AuthenticationFailedException::class);

        $this->makeDriver()->connect($this->config(['username' => 'dbstudio_no_such_user', 'password' => 'x']));
    }

    public function test_unknown_database_fails_to_connect(): void
    {
        $this->expectException(ConnectionFailedException::class);

        $this->makeDriver()->connect($this->config(['database' => 'dbstudio_it_does_not_exist']));
    }

    public function test_closed_port_fails_fast(): void
    {
        $started = microtime(true);

        try {
            $this->makeDriver()->connect($this->config(['port' => 1]));
            $this->fail('Expected the connection to be refused.');
        } catch (DatabaseConnectionException $exception) {
            $this->assertInstanceOf(ConnectionFailedException::class, $exception);
        }

        $this->assertLessThan(6, microtime(true) - $started);
    }

    public function test_unresolvable_host_fails(): void
    {
        $this->expectException(ConnectionFailedException::class);

        $this->makeDriver()->connect($this->config(['host' => 'dbstudio-no-such-host.invalid']));
    }

    public function test_connect_timeout_is_enforced(): void
    {
        // TEST-NET-1 style unroutable address: packets are dropped, nothing answers.
        $started = microtime(true);

        try {
            $this->makeDriver()->connect($this->config(['host' => '10.255.255.1', 'connectTimeoutSeconds' => 2]));
            $this->fail('Expected the connection attempt to time out.');
        } catch (ConnectionTimeoutException $exception) {
            $this->assertSame('connection_timeout', $exception->errorCode());
        } catch (ConnectionFailedException $exception) {
            $this->markTestSkipped('This network rejects 10.255.255.1 instead of dropping packets: '.$exception->getMessage());
        }

        $elapsed = microtime(true) - $started;
        $this->assertGreaterThan(1.5, $elapsed);
        $this->assertLessThan(8, $elapsed, 'The connect timeout must bound the attempt.');
    }
}
