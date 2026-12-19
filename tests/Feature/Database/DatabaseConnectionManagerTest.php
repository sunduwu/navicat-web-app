<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Contracts\Network\HostResolverInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\SshTunnelConfig;
use App\Data\Database\ConnectionLimits;
use App\Enums\DatabaseType;
use App\Events\Database\ConnectionClosed;
use App\Events\Database\ConnectionFailed;
use App\Events\Database\ConnectionOpened;
use App\Events\Database\ConnectionTested;
use App\Exceptions\Database\AuthenticationFailedException;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\ConnectionNotAllowedException;
use App\Exceptions\Database\DriverNotRegisteredException;
use App\Exceptions\Database\DriverUnavailableException;
use App\Exceptions\Database\SshTunnelException;
use App\Services\Database\ConnectionPolicy;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Database\DriverRegistry;
use App\Support\Database\ErrorMessageSanitizer;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Event;
use Psr\Log\NullLogger;
use RuntimeException;
use Tests\Fixtures\Drivers\FakeDriver;
use Tests\Fixtures\Drivers\FakeMySqlDriver;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\TestCase;

class DatabaseConnectionManagerTest extends TestCase
{
    private float $now = 1000.0;

    /** @var list<string> Extensions the inspector reports as missing. */
    private array $missingExtensions = [];

    protected function setUp(): void
    {
        parent::setUp();

        FakeDriver::reset();
        Event::fake();
    }

    private function manager(?ConnectionLimits $limits = null): DatabaseConnectionManager
    {
        $registry = new DriverRegistry($this->app);
        $registry->register(DatabaseType::MySQL, FakeMySqlDriver::class);

        $resolver = new class implements HostResolverInterface
        {
            public function resolve(string $host): array
            {
                return match ($host) {
                    'db.example.com' => ['203.0.113.10'],
                    'metadata.example.com' => ['169.254.169.254'],
                    default => [],
                };
            }
        };

        return new DatabaseConnectionManager(
            $registry,
            new CallbackExtensionInspector(fn (string $extension): bool => ! in_array($extension, $this->missingExtensions, true)),
            new ConnectionPolicy($resolver, ['allow_loopback' => false, 'allow_private' => true], []),
            $this->app->make(Dispatcher::class),
            new ErrorMessageSanitizer,
            new NullLogger,
            $limits ?? new ConnectionLimits(connectTimeoutMax: 20, queryTimeoutMax: 120, defaultMaxRows: 500, hardMaxRows: 2000, pingAfterIdleSeconds: 30),
            'test-key',
            fn (): float => $this->now,
        );
    }

    private function config(string $password = 'Secret-Pass-1', string $host = 'db.example.com', ?string $database = 'shop'): ConnectionConfig
    {
        return new ConnectionConfig('profile:1', DatabaseType::MySQL, host: $host, username: 'app', password: $password, database: $database);
    }

    public function test_connections_are_reused_within_a_request(): void
    {
        $manager = $this->manager();

        $first = $manager->connection($this->config());
        $second = $manager->connection($this->config());

        $this->assertSame($first, $second);
        $this->assertSame(['connect:shop'], FakeDriver::$log);
        Event::assertDispatchedTimes(ConnectionOpened::class, 1);
    }

    public function test_each_database_gets_its_own_connection(): void
    {
        $manager = $this->manager();

        $shop = $manager->connection($this->config());
        $billing = $manager->connection($this->config(), 'billing');

        $this->assertNotSame($shop, $billing);
        $this->assertTrue($manager->isOpen('profile:1', 'billing'));
        $this->assertSame(['connect:shop', 'connect:billing'], FakeDriver::$log);
    }

    public function test_driver_receives_policy_validated_address_and_clamped_timeouts(): void
    {
        $config = new ConnectionConfig('profile:1', DatabaseType::MySQL, host: 'db.example.com', connectTimeoutSeconds: 999, queryTimeoutSeconds: 999);

        $this->manager()->connection($config);

        $this->assertSame('203.0.113.10', FakeDriver::$lastConfig?->connectHost());
        $this->assertSame(20, FakeDriver::$lastConfig->connectTimeoutSeconds);
        $this->assertSame(120, FakeDriver::$lastConfig->queryTimeoutSeconds);
    }

    public function test_changed_settings_reopen_the_connection(): void
    {
        $manager = $this->manager();

        $first = $manager->connection($this->config());
        $second = $manager->connection($this->config('New-Password-2'));

        $this->assertNotSame($first, $second);
        $this->assertFalse($first->isConnected());
        Event::assertDispatched(ConnectionClosed::class, fn (ConnectionClosed $event): bool => $event->reason === 'settings_changed');
        Event::assertDispatched(ConnectionOpened::class, fn (ConnectionOpened $event): bool => $event->reconnected);
    }

    public function test_idle_connections_are_pinged_and_reopened_when_dead(): void
    {
        $manager = $this->manager();
        $first = $manager->connection($this->config());

        $this->now += 10;
        $manager->connection($this->config());
        $this->assertNotContains('ping', FakeDriver::$log, 'Recently used connections are not pinged.');

        $this->now += 31;
        $this->assertSame($first, $manager->connection($this->config()));
        $this->assertContains('ping', FakeDriver::$log);

        FakeDriver::$pingResult = false;
        $this->now += 31;
        $third = $manager->connection($this->config());

        $this->assertNotSame($first, $third);
        Event::assertDispatched(ConnectionClosed::class, fn (ConnectionClosed $event): bool => $event->reason === 'stale');
    }

    public function test_disconnected_drivers_are_replaced(): void
    {
        $manager = $this->manager();
        $first = $manager->connection($this->config());
        $first->disconnect();

        $this->assertNotSame($first, $manager->connection($this->config()));
    }

    public function test_connect_failures_are_sanitized_reported_and_not_cached(): void
    {
        FakeDriver::$failConnectWith = new AuthenticationFailedException('Access denied for app using password Secret-Pass-1');
        $manager = $this->manager();

        try {
            $manager->connection($this->config());
            $this->fail('Expected an exception.');
        } catch (AuthenticationFailedException $exception) {
            $this->assertStringNotContainsString('Secret-Pass-1', $exception->getMessage());
            $this->assertSame('authentication_failed', $exception->errorCode());
        }

        $this->assertFalse($manager->isOpen('profile:1', 'shop'));
        Event::assertDispatched(ConnectionFailed::class, fn (ConnectionFailed $event): bool => $event->errorCode === 'authentication_failed');
    }

    public function test_unexpected_errors_become_a_generic_connection_failure(): void
    {
        FakeDriver::$failConnectWith = new RuntimeException('SQLSTATE[HY000] dsn=mysql:host=x;password=Secret-Pass-1');

        $this->expectException(ConnectionFailedException::class);
        $this->expectExceptionMessage('An unexpected error occurred while connecting to the database.');

        $this->manager()->connection($this->config());
    }

    public function test_policy_is_enforced_before_any_driver_io(): void
    {
        try {
            $this->manager()->connection($this->config(host: 'metadata.example.com'));
            $this->fail('Expected an exception.');
        } catch (ConnectionNotAllowedException) {
            $this->assertSame([], FakeDriver::$log);
        }
    }

    public function test_unregistered_engines_and_ssh_are_rejected(): void
    {
        try {
            $this->manager()->connection(new ConnectionConfig('x', DatabaseType::Oracle, host: 'db.example.com'));
            $this->fail('Expected an exception.');
        } catch (DriverNotRegisteredException $exception) {
            $this->assertSame('driver_unavailable', $exception->errorCode());
        }

        // No tunnel factory in this manager: SSH is unavailable, and said so.
        $this->expectException(SshTunnelException::class);
        $this->manager()->connection(new ConnectionConfig('x', DatabaseType::MySQL, host: 'db.example.com', ssh: new SshTunnelConfig('b', 22, 'u')));
    }

    public function test_engine_with_missing_php_extension_is_rejected_before_driver_io(): void
    {
        $this->missingExtensions = ['pdo_mysql'];

        try {
            $this->manager()->connection($this->config());
            $this->fail('Expected an exception.');
        } catch (DriverUnavailableException $exception) {
            $this->assertSame('driver_unavailable', $exception->errorCode());
            $this->assertStringContainsString('pdo_mysql', $exception->getMessage());
            $this->assertSame([], FakeDriver::$log);
        }
    }

    public function test_test_uses_a_throwaway_connection_and_reports_latency(): void
    {
        $manager = $this->manager();

        $result = $manager->test($this->config());

        $this->assertTrue($result->success);
        $this->assertSame('fake-1.0', $result->serverVersion);
        $this->assertNotNull($result->latencyMs);
        $this->assertSame(['connect:shop', 'disconnect'], FakeDriver::$log);
        $this->assertSame([], $manager->openConnections());
        Event::assertDispatched(ConnectionTested::class, fn (ConnectionTested $event): bool => $event->success);
    }

    public function test_test_returns_failures_instead_of_throwing(): void
    {
        $blocked = $this->manager()->test($this->config(host: 'metadata.example.com'));
        $this->assertFalse($blocked->success);
        $this->assertSame('connection_not_allowed', $blocked->errorCode);

        FakeDriver::$failConnectWith = new ConnectionFailedException('Connection refused (password=Secret-Pass-1)');
        $failed = $this->manager()->test($this->config());
        $this->assertFalse($failed->success);
        $this->assertSame('connection_failed', $failed->errorCode);
        $this->assertStringNotContainsString('Secret-Pass-1', $failed->message);
    }

    public function test_disconnect_closes_every_database_of_a_connection(): void
    {
        $manager = $this->manager();
        $manager->connection($this->config());
        $manager->connection($this->config(), 'billing');
        $manager->connection(new ConnectionConfig('profile:2', DatabaseType::MySQL, host: 'db.example.com'));

        $manager->disconnect('profile:1');

        $this->assertSame([['connectionId' => 'profile:2', 'database' => null]], $manager->openConnections());

        $manager->disconnectAll();
        $this->assertSame([], $manager->openConnections());
    }

    public function test_query_options_are_clamped_to_server_limits(): void
    {
        $manager = $this->manager();

        $default = $manager->queryOptions();
        $this->assertSame([500, 30], [$default->maxRows, $default->timeoutSeconds]);

        $huge = $manager->queryOptions(maxRows: 1_000_000, timeoutSeconds: 99_999, readOnly: true);
        $this->assertSame([2000, 120, true], [$huge->maxRows, $huge->timeoutSeconds, $huge->readOnly]);

        $tiny = $manager->queryOptions(maxRows: -5, timeoutSeconds: 0);
        $this->assertSame([1, 1], [$tiny->maxRows, $tiny->timeoutSeconds]);
    }

    public function test_container_scopes_the_manager_and_releases_connections_on_terminate(): void
    {
        $this->app->instance(ConnectionPolicy::class, new ConnectionPolicy(
            new class implements HostResolverInterface
            {
                public function resolve(string $host): array
                {
                    return ['203.0.113.10'];
                }
            },
            [],
            [],
        ));
        $registry = new DriverRegistry($this->app);
        $registry->register(DatabaseType::MySQL, FakeMySqlDriver::class);
        $this->app->instance(DriverRegistry::class, $registry);

        $manager = $this->app->make(DatabaseConnectionManager::class);
        $this->assertSame($manager, $this->app->make(DatabaseConnectionManager::class));

        $driver = $manager->connection($this->config());
        $this->app->terminate();

        $this->assertFalse($driver->isConnected());
        Event::assertDispatched(ConnectionClosed::class, fn (ConnectionClosed $event): bool => $event->reason === 'shutdown');
    }
}
