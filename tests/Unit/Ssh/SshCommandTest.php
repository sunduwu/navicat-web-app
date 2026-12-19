<?php

declare(strict_types=1);

namespace Tests\Unit\Ssh;

use App\Data\Database\Connection\SshTunnelConfig;
use App\Services\Database\Ssh\SshCommand;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SshCommandTest extends TestCase
{
    private const SECRETS = ['pw-very-secret', 'phrase-very-secret', 'KEY-MATERIAL'];

    /**
     * @return list<string>
     */
    private function command(SshTunnelConfig $ssh, ?string $keyFile = null, string $target = 'db.internal', int $targetPort = 5432): array
    {
        return SshCommand::forTunnel('/usr/bin/ssh', $ssh, '/tmp/known', '/tmp/empty', $keyFile, 40123, $target, $targetPort, 7);
    }

    public function test_a_password_tunnel(): void
    {
        $ssh = new SshTunnelConfig('bastion.example.com', 2222, 'tunnel', 'pw-very-secret', hostKey: 'ssh-ed25519 AAAA', resolvedAddress: '203.0.113.10');

        $this->assertSame([
            '/usr/bin/ssh', '-N', '-T', '-F', '/tmp/empty',
            '-o', 'BatchMode=no', '-o', 'NumberOfPasswordPrompts=1',
            '-o', 'StrictHostKeyChecking=yes', '-o', 'UserKnownHostsFile=/tmp/known', '-o', 'GlobalKnownHostsFile=/tmp/empty',
            '-o', 'HostKeyAlias=dbstudio-tunnel', '-o', 'CheckHostIP=no', '-o', 'UpdateHostKeys=no',
            '-o', 'IdentitiesOnly=yes', '-o', 'IdentityFile=none', '-o', 'IdentityAgent=none',
            '-o', 'PreferredAuthentications=password', '-o', 'PubkeyAuthentication=no', '-o', 'PasswordAuthentication=yes',
            '-o', 'KbdInteractiveAuthentication=no', '-o', 'GSSAPIAuthentication=no', '-o', 'HostbasedAuthentication=no',
            '-o', 'ExitOnForwardFailure=yes', '-o', 'ConnectTimeout=7', '-o', 'ServerAliveInterval=15', '-o', 'ServerAliveCountMax=2',
            '-o', 'ControlMaster=no', '-o', 'ControlPath=none', '-o', 'PermitLocalCommand=no', '-o', 'ProxyCommand=none', '-o', 'ProxyJump=none',
            '-o', 'ForwardAgent=no', '-o', 'ForwardX11=no', '-o', 'Tunnel=no', '-o', 'LogLevel=DEBUG1',
            '-L', '127.0.0.1:40123:db.internal:5432',
            '-p', '2222', '-l', 'tunnel', '--', '203.0.113.10',
        ], $this->command($ssh));
    }

    public function test_a_key_without_passphrase_runs_in_batch_mode(): void
    {
        $command = $this->command(new SshTunnelConfig('bastion.example.com', 22, 'tunnel', privateKey: 'KEY-MATERIAL', hostKey: 'ssh-ed25519 AAAA'), '/tmp/key');

        $this->assertContains('BatchMode=yes', $command);
        $this->assertContains('IdentityFile=/tmp/key', $command);
        $this->assertContains('PreferredAuthentications=publickey', $command);
        $this->assertContains('PubkeyAuthentication=yes', $command);
        $this->assertContains('PasswordAuthentication=no', $command);
        $this->assertSame('bastion.example.com', end($command), 'the host itself without a checked address');
    }

    public function test_a_key_with_a_passphrase_asks_once(): void
    {
        $command = $this->command(new SshTunnelConfig('bastion.example.com', 22, 'tunnel', privateKey: 'KEY-MATERIAL', passphrase: 'phrase-very-secret', hostKey: 'ssh-ed25519 AAAA'), '/tmp/key');

        $this->assertContains('BatchMode=no', $command);
        $this->assertContains('NumberOfPasswordPrompts=1', $command);
        $this->assertContains('PreferredAuthentications=publickey', $command);
    }

    public function test_no_secret_is_ever_an_argument(): void
    {
        $configs = [
            new SshTunnelConfig('b.example.com', 22, 'u', 'pw-very-secret', hostKey: 'k'),
            new SshTunnelConfig('b.example.com', 22, 'u', privateKey: 'KEY-MATERIAL', passphrase: 'phrase-very-secret', hostKey: 'k'),
        ];

        foreach ($configs as $ssh) {
            $joined = implode(' ', $this->command($ssh, '/tmp/key'));

            foreach (self::SECRETS as $secret) {
                $this->assertStringNotContainsString($secret, $joined);
            }
        }
    }

    public function test_an_ipv6_target_is_bracketed(): void
    {
        $command = $this->command(new SshTunnelConfig('b.example.com', 22, 'u', 'pw', hostKey: 'k'), target: 'fd00::5');

        $this->assertContains('127.0.0.1:40123:[fd00::5]:5432', $command);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function dashedValues(): iterable
    {
        yield 'host' => ['-oProxyCommand=calc', 'tunnel', 'db.internal'];
        yield 'user' => ['bastion.example.com', '-x', 'db.internal'];
        yield 'target' => ['bastion.example.com', 'tunnel', '-Lfoo'];
        yield 'space in target' => ['bastion.example.com', 'tunnel', 'db internal'];
        yield 'colon in user' => ['bastion.example.com', 'a:b', 'db.internal'];
    }

    #[DataProvider('dashedValues')]
    public function test_values_starting_with_a_dash_are_refused(string $host, string $user, string $target): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->command(new SshTunnelConfig($host, 22, $user, 'pw', hostKey: 'k'), target: $target);
    }

    public function test_a_tunnel_needs_a_pinned_host_key(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->command(new SshTunnelConfig('b.example.com', 22, 'u', 'pw'));
    }
}
