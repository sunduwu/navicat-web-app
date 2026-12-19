<?php

declare(strict_types=1);

namespace App\Services\Database\Ssh;

use App\Exceptions\Database\SshTunnelException;
use SensitiveParameter;
use Symfony\Component\Process\Process;

/**
 * One running `ssh -N -L` process: a local port on 127.0.0.1 forwarded to the database
 * through the SSH server. Stopped by stop() or when the object goes away; whatever
 * survives a hard crash is stopped later by SshTunnelFactory::prune().
 */
final class SshTunnel
{
    private bool $stopped = false;

    public function __construct(
        #[SensitiveParameter] private readonly Process $process,
        private readonly int $localPort,
        private readonly string $sshHost,
        private readonly string $pidFile,
    ) {}

    public function localPort(): int
    {
        return $this->localPort;
    }

    public function isRunning(): bool
    {
        return ! $this->stopped && $this->process->isRunning();
    }

    public function pid(): ?int
    {
        return $this->process->getPid();
    }

    /**
     * Why the tunnel let a connection down, if ssh said so: the database could not be
     * reached from the SSH server, or ssh itself ended. Null when the tunnel looks fine.
     */
    public function failure(): ?SshTunnelException
    {
        $stderr = $this->process->getErrorOutput();
        $code = SshErrorClassifier::classify($stderr);

        if ($code === 'ssh_forward_failed' || ! $this->process->isRunning()) {
            return SshErrorClassifier::exception($code === SshErrorClassifier::PORT_TAKEN ? 'ssh_failed' : $code, $this->sshHost);
        }

        return null;
    }

    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }

        $this->stopped = true;

        if ($this->process->isRunning()) {
            // SIGTERM, then SIGKILL after 2 s (taskkill /F /T on Windows).
            $this->process->stop(2);
        }

        if (is_file($this->pidFile)) {
            @unlink($this->pidFile);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['localPort' => $this->localPort, 'sshHost' => $this->sshHost, 'pid' => $this->process->getPid(), 'running' => $this->isRunning()];
    }

    public function __destruct()
    {
        $this->stop();
    }
}
