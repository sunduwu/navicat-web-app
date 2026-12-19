<?php

declare(strict_types=1);

namespace Tests\Integration\Ssh;

use App\Data\Database\Connection\SshTunnelConfig;
use App\Services\Database\Ssh\SshHostKeyScanner;
use App\Services\Database\Ssh\SshTunnelFactory;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Tests against a real SSH server, from .env.testing:
 * DB_IT_SSH_HOST / _PORT / _USERNAME, and any of _PASSWORD, _KEY (a private key file
 * without passphrase), _KEY_ENCRYPTED + _KEY_PASSPHRASE. Skipped when they are absent.
 */
#[Group('integration')]
abstract class SshIntegrationTestCase extends TestCase
{
    protected string $runtime;

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->env('DB_IT_SSH_HOST') === null || $this->env('DB_IT_SSH_USERNAME') === null) {
            $this->markTestSkipped('DB_IT_SSH_HOST / DB_IT_SSH_USERNAME are not set in .env.testing.');
        }

        if (! SshTunnelFactory::usableBinary((string) config('database-connections.ssh.binary'))) {
            $this->markTestSkipped('The SSH client is not installed.');
        }

        $this->runtime = storage_path('framework/testing/ssh-'.bin2hex(random_bytes(4)));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->runtime.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            is_dir($file) ? @rmdir($file) : @unlink($file);
        }

        @rmdir($this->runtime);

        parent::tearDown();
    }

    protected function env(string $key): ?string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    protected function factory(int $startTimeout = 15): SshTunnelFactory
    {
        return new SshTunnelFactory(
            (string) config('database-connections.ssh.binary'),
            $this->runtime,
            resource_path('ssh'),
            PHP_BINARY,
            $startTimeout,
        );
    }

    protected function sshPort(): int
    {
        return (int) ($this->env('DB_IT_SSH_PORT') ?? 22);
    }

    /** The server's host key line, read the way the app reads it. */
    protected function hostKey(): string
    {
        return $this->scanner()->scan((string) $this->env('DB_IT_SSH_HOST'), $this->sshPort(), 5, 'test')->keyLine;
    }

    protected function scanner(): SshHostKeyScanner
    {
        return new SshHostKeyScanner((string) config('database-connections.ssh.binary'), $this->runtime);
    }

    protected function keyFile(string $name): string
    {
        $path = $this->env($name);

        if ($path === null || ! is_file($path)) {
            $this->markTestSkipped($name.' is not set in .env.testing.');
        }

        return (string) file_get_contents($path);
    }

    protected function withPassword(?string $password = null): SshTunnelConfig
    {
        $password ??= $this->env('DB_IT_SSH_PASSWORD');

        if ($password === null) {
            $this->markTestSkipped('DB_IT_SSH_PASSWORD is not set in .env.testing.');
        }

        return new SshTunnelConfig((string) $this->env('DB_IT_SSH_HOST'), $this->sshPort(), (string) $this->env('DB_IT_SSH_USERNAME'), $password, hostKey: $this->hostKey());
    }

    protected function withKey(bool $encrypted = false, ?string $passphrase = null): SshTunnelConfig
    {
        $key = $this->keyFile($encrypted ? 'DB_IT_SSH_KEY_ENCRYPTED' : 'DB_IT_SSH_KEY');
        $passphrase = $encrypted ? ($passphrase ?? $this->env('DB_IT_SSH_KEY_PASSPHRASE')) : null;

        return new SshTunnelConfig((string) $this->env('DB_IT_SSH_HOST'), $this->sshPort(), (string) $this->env('DB_IT_SSH_USERNAME'), privateKey: $key, passphrase: $passphrase, hostKey: $this->hostKey());
    }

    /** A port nothing listens on, as seen from the SSH server (its own loopback). */
    protected function closedPort(): int
    {
        return 1;
    }
}
