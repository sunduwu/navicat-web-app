<?php

declare(strict_types=1);

namespace App\Data\Database\Connection;

final readonly class ConnectionTestResult
{
    /**
     * @param  string  $message  User-safe message (never contains credentials).
     * @param  string|null  $errorCode  Machine-readable category, e.g. "authentication_failed".
     */
    public function __construct(
        public bool $success,
        public string $message,
        public ?string $serverVersion = null,
        public ?float $latencyMs = null,
        public ?string $errorCode = null,
        public bool $encrypted = false,
        public ?ScannedHostKey $hostKey = null,
    ) {}

    /**
     * The SSH server's key is not trusted yet: the test stops and shows it.
     */
    public static function hostKeyUnverified(ScannedHostKey $key, string $sshHost): self
    {
        return new self(false, sprintf('The host key of the SSH server %s is not trusted yet. Compare its fingerprint with the server\'s, then trust it.', $sshHost), errorCode: 'ssh_host_key_unverified', hostKey: $key);
    }

    public static function succeeded(?string $serverVersion, bool $encrypted = false): self
    {
        return new self(true, 'Connection successful.', $serverVersion, encrypted: $encrypted);
    }

    public static function failed(string $message, string $errorCode): self
    {
        return new self(false, $message, errorCode: $errorCode);
    }

    public function withLatency(float $latencyMs): self
    {
        return new self($this->success, $this->message, $this->serverVersion, round($latencyMs, 2), $this->errorCode, $this->encrypted, $this->hostKey);
    }
}
