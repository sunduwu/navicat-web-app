<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Contracts\Network\HostResolverInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\SshTunnelConfig;
use App\Enums\DatabaseType;
use App\Exceptions\Database\ConnectionNotAllowedException;
use App\Services\Database\ConnectionPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The network rules for a connection through an SSH tunnel (spec §3).
 */
final class ConnectionPolicySshTest extends TestCase
{
    /** @var list<string> */
    private array $lookups = [];

    /**
     * @param  array<string, mixed>  $network
     * @param  list<int>  $sshPorts
     */
    private function policy(array $network = [], array $sshPorts = [22]): ConnectionPolicy
    {
        $lookups = &$this->lookups;
        $resolver = new class($lookups) implements HostResolverInterface
        {
            /** @param list<string> $lookups */
            public function __construct(private array &$lookups) {}

            public function resolve(string $host): array
            {
                $this->lookups[] = $host;

                return match ($host) {
                    'bastion.example.com' => ['203.0.113.10'],
                    'evil.example.com' => ['169.254.169.254'],
                    default => filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : [],
                };
            }
        };

        return new ConnectionPolicy($resolver, $network + ['allow_loopback' => false, 'allow_private' => true], [], [], $sshPorts);
    }

    private function ssh(string $host = 'bastion.example.com', int $port = 22): SshTunnelConfig
    {
        return new SshTunnelConfig($host, $port, 'tunnel', 'secret');
    }

    private function target(string $host, ?int $port = 5432): ConnectionConfig
    {
        return new ConnectionConfig('t', DatabaseType::PostgreSQL, host: $host, port: $port, username: 'app');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blockedTargets(): iterable
    {
        yield 'cloud metadata' => ['169.254.169.254'];
        yield 'this network' => ['0.0.0.0'];
        yield 'mapped metadata' => ['::ffff:169.254.169.254'];
        // The SSH server resolves these old inet_aton forms to 169.254.169.254.
        yield 'metadata as one decimal number' => ['2852039166'];
        yield 'metadata in hex' => ['0xa9fea9fe'];
        yield 'metadata in octal parts' => ['0251.0376.0251.0376'];
        yield 'metadata with a hex last part' => ['169.254.0xa9fe'];
    }

    #[DataProvider('blockedTargets')]
    public function test_reserved_addresses_behind_the_tunnel_are_refused(string $host): void
    {
        $this->expectException(ConnectionNotAllowedException::class);

        $this->policy()->authorizeSsh($this->ssh(), $this->target($host));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allowedTargets(): iterable
    {
        yield 'the bastion itself' => ['127.0.0.1'];
        yield 'a private address' => ['10.0.0.5'];
        yield 'a name the bastion resolves' => ['db.internal'];
    }

    #[DataProvider('allowedTargets')]
    public function test_loopback_private_and_names_behind_the_tunnel_are_allowed(string $host): void
    {
        [$ssh, $target] = $this->policy()->authorizeSsh($this->ssh(), $this->target($host));

        $this->assertSame('203.0.113.10', $ssh->resolvedAddress);
        $this->assertSame($host, $target->host);
        // The name behind the tunnel is resolved by the bastion, never here.
        $this->assertSame(['bastion.example.com'], $this->lookups);
    }

    public function test_an_address_in_blocked_cidrs_behind_the_tunnel_is_refused(): void
    {
        $this->expectException(ConnectionNotAllowedException::class);

        $this->policy(['blocked_cidrs' => ['10.9.0.0/16']])->authorizeSsh($this->ssh(), $this->target('10.9.1.1'));
    }

    public function test_a_target_port_outside_the_allowed_list_is_refused(): void
    {
        $this->expectException(ConnectionNotAllowedException::class);
        $this->expectExceptionMessage('Port 6379 is not allowed');

        $this->policy(['allowed_ports' => [5432]])->authorizeSsh($this->ssh(), $this->target('127.0.0.1', 6379));
    }

    public function test_an_ssh_host_in_a_blocked_range_is_refused(): void
    {
        $this->expectException(ConnectionNotAllowedException::class);

        $this->policy()->authorizeSsh($this->ssh('evil.example.com'), $this->target('127.0.0.1'));
    }

    public function test_an_ssh_host_on_loopback_follows_the_loopback_rule(): void
    {
        $this->expectException(ConnectionNotAllowedException::class);

        $this->policy()->authorizeSsh($this->ssh('127.0.0.1'), $this->target('127.0.0.1'));
    }

    public function test_an_ssh_port_outside_the_ssh_ports_is_refused(): void
    {
        $this->expectException(ConnectionNotAllowedException::class);
        $this->expectExceptionMessage('SSH port 2222 is not allowed');

        $this->policy()->authorizeSsh($this->ssh(port: 2222), $this->target('127.0.0.1'));
    }

    public function test_scan_and_tunnel_use_the_authorised_address(): void
    {
        [$ssh] = $this->policy([], [22, 2222])->authorizeSsh($this->ssh(port: 2222), $this->target('db.internal'));

        $this->assertSame('203.0.113.10', $ssh->connectHost());
        $this->assertSame('bastion.example.com', $ssh->host);
        $this->assertSame(['bastion.example.com'], $this->lookups, 'resolved once');
    }
}
