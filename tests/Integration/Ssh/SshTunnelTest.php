<?php

declare(strict_types=1);

namespace Tests\Integration\Ssh;

use App\Data\Database\Connection\SshTunnelConfig;
use App\Exceptions\Database\SshTunnelException;
use App\Services\Database\Ssh\SshTunnel;
use Symfony\Component\Process\Process;

/**
 * The tunnel process itself: authentication, host keys, failures, clean-up (spec §4).
 */
final class SshTunnelTest extends SshIntegrationTestCase
{
    private function open(SshTunnelConfig $ssh, int $targetPort = 5432): SshTunnel
    {
        return $this->factory()->open($ssh, '127.0.0.1', $targetPort, 5);
    }

    private function assertForwards(SshTunnel $tunnel): void
    {
        $this->assertTrue($tunnel->isRunning());
        $socket = @fsockopen('127.0.0.1', $tunnel->localPort(), $errorCode, $errorMessage, 3);
        $this->assertNotFalse($socket, 'the local port accepts connections');
        fclose($socket);
    }

    private function assertRefusedWith(string $code, callable $open): SshTunnelException
    {
        try {
            $open();
        } catch (SshTunnelException $exception) {
            $this->assertSame($code, $exception->errorCode(), $exception->getMessage());

            return $exception;
        }

        $this->fail('Expected '.$code);
    }

    public function test_password_authentication_works(): void
    {
        $tunnel = $this->open($this->withPassword());

        $this->assertForwards($tunnel);
        $tunnel->stop();
    }

    public function test_key_authentication_works(): void
    {
        $tunnel = $this->open($this->withKey());

        $this->assertForwards($tunnel);
        $tunnel->stop();
    }

    public function test_a_key_with_a_passphrase_works(): void
    {
        $tunnel = $this->open($this->withKey(encrypted: true));

        $this->assertForwards($tunnel);
        $tunnel->stop();
    }

    public function test_a_wrong_passphrase_fails_fast(): void
    {
        $started = microtime(true);
        $this->assertRefusedWith('ssh_auth_failed', fn () => $this->open($this->withKey(encrypted: true, passphrase: 'not-the-phrase')));

        $this->assertLessThan(5, microtime(true) - $started);
    }

    public function test_a_wrong_password_fails_fast(): void
    {
        $this->withPassword();
        $started = microtime(true);
        $this->assertRefusedWith('ssh_auth_failed', fn () => $this->open($this->withPassword('not-the-password-'.bin2hex(random_bytes(3)))));

        $this->assertLessThan(5, microtime(true) - $started);
    }

    public function test_a_changed_host_key_is_refused(): void
    {
        $ssh = $this->withKey()->withHostKey('ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl');

        $exception = $this->assertRefusedWith('ssh_host_key_changed', fn () => $this->open($ssh));
        $this->assertSame("The SSH server's host key changed. If you expected this, forget the stored key and test again.", $exception->getMessage());
    }

    public function test_forwarding_to_a_closed_port_is_reported(): void
    {
        $tunnel = $this->open($this->withKey(), $this->closedPort());
        $socket = @fsockopen('127.0.0.1', $tunnel->localPort(), $errorCode, $errorMessage, 3);

        if ($socket !== false) {
            stream_set_timeout($socket, 3);
            fread($socket, 1);
            fclose($socket);
        }

        $deadline = microtime(true) + 3;

        while ($tunnel->failure() === null && microtime(true) < $deadline) {
            usleep(50_000);
        }

        $this->assertSame('ssh_forward_failed', $tunnel->failure()?->errorCode());
        $tunnel->stop();
    }

    public function test_stop_ends_the_process_and_deletes_the_files(): void
    {
        $tunnel = $this->open($this->withKey(encrypted: true));
        $pid = $tunnel->pid();

        // Key, known_hosts and askpass marker are gone once ssh has authenticated.
        $this->assertSame([], glob($this->runtime.DIRECTORY_SEPARATOR.'start-*') ?: []);
        $this->assertCount(1, glob($this->runtime.DIRECTORY_SEPARATOR.'*.pid') ?: []);

        $tunnel->stop();

        $this->assertFalse($tunnel->isRunning());
        $this->assertSame([], glob($this->runtime.DIRECTORY_SEPARATOR.'*') ?: []);
        $this->assertNotNull($pid);
        $this->assertFalse($this->processExists($pid));
    }

    public function test_a_tunnel_object_that_goes_away_stops_its_process(): void
    {
        $tunnel = $this->open($this->withKey());
        $pid = (int) $tunnel->pid();
        unset($tunnel);

        $this->assertFalse($this->processExists($pid));
    }

    public function test_a_fatal_error_after_the_tunnel_started_leaves_no_ssh_behind(): void
    {
        $this->keyFile('DB_IT_SSH_KEY');
        $child = $this->child('fatal');
        $child->run();

        $pid = $this->tunnelPid();
        $this->assertTrue($this->eventually(fn (): bool => ! $this->alive($pid) && $this->ourSsh() === 0), 'The tunnel outlived the fatal error.');
        $this->assertSame([], glob($this->runtime.DIRECTORY_SEPARATOR.'start-*') ?: [], 'The key folder outlived the fatal error.');
    }

    public function test_prune_stops_a_tunnel_whose_request_was_killed(): void
    {
        $this->keyFile('DB_IT_SSH_KEY');
        $child = $this->child('wait');
        $child->start();
        $pid = null;
        $deadline = microtime(true) + 30;

        while ($pid === null && microtime(true) < $deadline && $child->isRunning()) {
            usleep(100_000);
            $pid = preg_match('/pid=(\d+)/', (string) @file_get_contents($this->runtime.DIRECTORY_SEPARATOR.'child-out.txt'), $match) === 1 ? (int) $match[1] : null;
        }

        $this->assertNotNull($pid, 'The child opened no tunnel.');

        // Killed without any chance to clean up, as a crashed PHP worker would be.
        PHP_OS_FAMILY === 'Windows'
            ? (new Process(['taskkill', '/F', '/PID', (string) $child->getPid()]))->run()
            : posix_kill((int) $child->getPid(), 9);
        $this->assertTrue($this->eventually(fn (): bool => $child->getStatus() === Process::STATUS_TERMINATED));
        $this->assertTrue($this->alive($pid), 'The orphaned tunnel should still run before prune.');

        $this->assertSame(1, $this->factory()->prune(-5));
        $this->assertTrue($this->eventually(fn (): bool => ! $this->alive($pid) && $this->ourSsh() === 0), 'Prune left the tunnel running.');
    }

    private function child(string $mode): Process
    {
        $process = new Process([PHP_BINARY, '-d', 'extension=pdo_pgsql', __DIR__.'/fixtures/tunnel-child.php', $this->runtime, $mode], base_path(), null, null, 60);
        // No pipes: an ssh left behind would hold them open.
        $process->disableOutput();

        return $process;
    }

    private function tunnelPid(): int
    {
        $found = preg_match('/pid=(\d+)/', (string) @file_get_contents($this->runtime.DIRECTORY_SEPARATOR.'child-out.txt'), $match) === 1;
        $this->assertTrue($found, 'The child opened no tunnel.');

        return (int) $match[1];
    }

    private function alive(int $pid): bool
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return posix_kill($pid, 0);
        }

        $list = new Process(['tasklist', '/FI', 'PID eq '.$pid, '/FO', 'CSV', '/NH']);
        $list->run();

        return str_contains($list->getOutput(), '"'.$pid.'"');
    }

    /** ssh processes whose command line names this test's runtime folder. */
    private function ourSsh(): int
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $count = 0;

            foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
                $count += str_contains((string) @file_get_contents($file), $this->runtime) && str_contains((string) @file_get_contents($file), 'ssh') ? 1 : 0;
            }

            return $count;
        }

        $list = new Process(['powershell', '-NoProfile', '-NonInteractive', '-Command',
            '@(Get-CimInstance Win32_Process -Filter "Name = \'ssh.exe\'" | Where-Object { $_.CommandLine -like \'*'.str_replace("'", "''", basename($this->runtime)).'*\' }).Count']);
        $list->run();

        return (int) trim($list->getOutput());
    }

    private function eventually(callable $condition, float $seconds = 10): bool
    {
        $deadline = microtime(true) + $seconds;

        do {
            if ($condition()) {
                return true;
            }

            usleep(200_000);
        } while (microtime(true) < $deadline);

        return false;
    }

    public function test_no_secret_reaches_the_exception(): void
    {
        $secret = 'wrong-phrase-'.bin2hex(random_bytes(4));
        $ssh = $this->withKey(encrypted: true, passphrase: $secret);

        $exception = $this->assertRefusedWith('ssh_auth_failed', fn () => $this->open($ssh));

        // The application's own frames (the test's frames hold the value it passed in).
        $frames = array_filter($exception->getTrace(), static fn (array $frame): bool => str_contains($frame['file'] ?? '', DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR));
        $text = $exception->getMessage().' '.print_r(array_values($frames), true);
        $this->assertStringNotContainsString($secret, $text);
        $this->assertStringNotContainsString('PRIVATE KEY', $text);
    }

    private function processExists(int $pid): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            exec('tasklist /FI "PID eq '.$pid.'" /NH 2>NUL', $lines);

            return str_contains(implode("\n", $lines), (string) $pid);
        }

        return file_exists('/proc/'.$pid);
    }
}
