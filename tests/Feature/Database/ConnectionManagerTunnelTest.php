<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Contracts\Network\HostResolverInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\SshTunnelConfig;
use App\Data\Database\ConnectionLimits;
use App\Enums\DatabaseType;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\SshTunnelException;
use App\Services\Database\ConnectionPolicy;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Database\DriverRegistry;
use App\Services\Database\Ssh\SshTunnel;
use App\Services\Database\Ssh\SshTunnelFactory;
use App\Support\Database\ErrorMessageSanitizer;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Event;
use Psr\Log\NullLogger;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Drivers\FakeDriver;
use Tests\Fixtures\Drivers\FakeMySqlDriver;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\TestCase;

/**
 * Connections through SSH tunnels in the connection manager (spec §4): the tunnel a
 * driver connects through, sharing between databases, and clean-up.
 */
class ConnectionManagerTunnelTest extends TestCase
{
    /** @var list<array{host: string, port: int, ssh: SshTunnelConfig}> */
    private array $opened = [];

    /** @var list<SshTunnel> */
    private array $tunnels = [];

    private ?SshTunnelException $failure = null;

    protected function setUp(): void
    {
        parent::setUp();

        FakeDriver::reset();
        Event::fake();
    }

    protected function tearDown(): void
    {
        foreach ($this->tunnels as $tunnel) {
            $tunnel->stop();
        }

        parent::tearDown();
    }

    private function manager(): DatabaseConnectionManager
    {
        $registry = new DriverRegistry($this->app);
        $registry->register(DatabaseType::MySQL, FakeMySqlDriver::class);

        $resolver = new class implements HostResolverInterface
        {
            public function resolve(string $host): array
            {
                return $host === 'bastion.example.com' ? ['203.0.113.10'] : [];
            }
        };

        $test = $this;
        $factory = new class($test) extends SshTunnelFactory
        {
            public function __construct(private readonly ConnectionManagerTunnelTest $test)
            {
                parent::__construct('/usr/bin/ssh', sys_get_temp_dir(), sys_get_temp_dir(), PHP_BINARY);
            }

            public function open(SshTunnelConfig $ssh, string $targetHost, int $targetPort, int $connectTimeout): SshTunnel
            {
                return $this->test->fakeTunnel($ssh, $targetHost, $targetPort);
            }
        };

        return new DatabaseConnectionManager(
            $registry,
            new CallbackExtensionInspector(static fn (): bool => true),
            new ConnectionPolicy($resolver, ['allow_loopback' => false, 'allow_private' => true], []),
            $this->app->make(Dispatcher::class),
            new ErrorMessageSanitizer,
            new NullLogger,
            new ConnectionLimits(connectTimeoutMax: 20, queryTimeoutMax: 120, defaultMaxRows: 500, hardMaxRows: 2000, pingAfterIdleSeconds: 30),
            'test-key',
            null,
            $factory,
            (bool) config('database-connections.ssh.enabled', true),
        );
    }

    /**
     * A tunnel around a real, idle process, so stopping it can be observed.
     */
    public function fakeTunnel(SshTunnelConfig $ssh, string $targetHost, int $targetPort): SshTunnel
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        $this->opened[] = ['host' => $targetHost, 'port' => $targetPort, 'ssh' => $ssh];
        $process = new Process([PHP_BINARY, '-r', 'sleep(60);']);
        $process->start();
        $tunnel = new SshTunnel($process, 40000 + count($this->opened), $ssh->host, sys_get_temp_dir().DIRECTORY_SEPARATOR.'none.pid');
        $this->tunnels[] = $tunnel;

        return $tunnel;
    }

    private function config(string $hostKey = 'ssh-ed25519 AAAA', ?string $database = 'shop', string $password = 'db-secret'): ConnectionConfig
    {
        return new ConnectionConfig(
            'profile:7',
            DatabaseType::MySQL,
            host: '10.0.0.5',
            port: 3306,
            username: 'app',
            password: $password,
            database: $database,
            ssh: new SshTunnelConfig('bastion.example.com', 22, 'tunnel', 'ssh-secret', hostKey: $hostKey),
        );
    }

    public function test_the_driver_connects_through_the_tunnel(): void
    {
        $this->manager()->connection($this->config());

        $this->assertSame([['10.0.0.5', 3306]], array_map(static fn (array $open): array => [$open['host'], $open['port']], $this->opened));
        $this->assertSame('203.0.113.10', $this->opened[0]['ssh']->resolvedAddress, 'the SSH host as the policy checked it');

        $config = FakeDriver::$lastConfig;
        $this->assertNotNull($config);
        $this->assertSame('127.0.0.1', $config->connectHost());
        $this->assertSame(40001, $config->connectPort());
        $this->assertSame('10.0.0.5', $config->host, 'the database host is kept for TLS name checks');
    }

    public function test_two_databases_of_one_profile_share_one_tunnel(): void
    {
        $manager = $this->manager();
        $manager->connection($this->config());
        $manager->connection($this->config(), 'billing');

        $this->assertCount(1, $this->opened);
        $this->assertSame(['connect:shop', 'connect:billing'], FakeDriver::$log);

        $manager->disconnect('profile:7');

        $this->assertFalse($this->tunnels[0]->isRunning(), 'stopped with the last connection that used it');
    }

    public function test_the_tunnel_stays_while_another_database_uses_it(): void
    {
        $manager = $this->manager();
        $manager->connection($this->config());
        $manager->connection($this->config(), 'billing');

        // Re-opened with another database password: the shop entry is closed and opened
        // again through the same tunnel, which billing keeps alive.
        $manager->connection($this->config(password: 'changed'));
        $this->assertCount(1, $this->opened);
        $this->assertTrue($this->tunnels[0]->isRunning());

        $manager->disconnectAll();
        $this->assertFalse($this->tunnels[0]->isRunning());
    }

    public function test_a_changed_host_key_opens_a_new_tunnel(): void
    {
        $manager = $this->manager();
        $manager->connection($this->config());
        $manager->connection($this->config('ssh-ed25519 BBBB'));

        $this->assertCount(2, $this->opened);
        $this->assertFalse($this->tunnels[0]->isRunning());
        $this->assertTrue($this->tunnels[1]->isRunning());
    }

    public function test_a_failed_connect_through_the_tunnel_leaves_no_process_or_file(): void
    {
        FakeDriver::$failConnectWith = new ConnectionFailedException('connection reset');

        try {
            $this->manager()->connection($this->config());
            $this->fail('Expected the connect to fail.');
        } catch (ConnectionFailedException) {
        }

        $this->assertCount(1, $this->tunnels);
        $this->assertFalse($this->tunnels[0]->isRunning());
    }

    public function test_a_test_connection_stops_its_tunnel(): void
    {
        $result = $this->manager()->test($this->config());

        $this->assertTrue($result->success);
        $this->assertFalse($this->tunnels[0]->isRunning());
    }

    public function test_a_tunnel_failure_is_the_reported_error(): void
    {
        $this->failure = new SshTunnelException('ssh_auth_failed', 'The SSH server bastion.example.com refused the user name, password or key.');

        $result = $this->manager()->test($this->config());

        $this->assertFalse($result->success);
        $this->assertSame('ssh_auth_failed', $result->errorCode);
    }

    public function test_tunnels_are_refused_when_ssh_is_switched_off(): void
    {
        config(['database-connections.ssh.enabled' => false]);

        $result = $this->manager()->test($this->config());

        $this->assertFalse($result->success);
        $this->assertSame('ssh_failed', $result->errorCode);
        $this->assertSame([], $this->opened);
    }
}
