<?php

declare(strict_types=1);

namespace App\Data\Database\Connection;

use LogicException;
use SensitiveParameter;

/**
 * SSH tunnel settings of one connection (Phase 8B).
 *
 * Exactly one way to authenticate is set: a password, or a private key (with an optional
 * passphrase). $hostKey is the pinned public key line; without it no tunnel is opened.
 * $resolvedAddress is the SSH host's address as ConnectionPolicy checked it: the key scan
 * and the tunnel both use it, so DNS cannot change between the check and the connection.
 */
final class SshTunnelConfig
{
    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly string $username,
        #[SensitiveParameter] private readonly ?string $password = null,
        #[SensitiveParameter] private readonly ?string $privateKey = null,
        #[SensitiveParameter] private readonly ?string $passphrase = null,
        public readonly ?string $hostKey = null,
        public readonly ?string $resolvedAddress = null,
    ) {}

    public function usesKey(): bool
    {
        return $this->privateKey !== null;
    }

    /** The address to connect to: the one the policy checked, else the host. */
    public function connectHost(): string
    {
        return $this->resolvedAddress ?? $this->host;
    }

    public function withResolvedAddress(?string $address): self
    {
        return new self($this->host, $this->port, $this->username, $this->password, $this->privateKey, $this->passphrase, $this->hostKey, $address);
    }

    public function withHostKey(?string $hostKey): self
    {
        return new self($this->host, $this->port, $this->username, $this->password, $this->privateKey, $this->passphrase, $hostKey, $this->resolvedAddress);
    }

    public function password(): ?string
    {
        return $this->password;
    }

    public function privateKey(): ?string
    {
        return $this->privateKey;
    }

    public function passphrase(): ?string
    {
        return $this->passphrase;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'host' => $this->host,
            'port' => $this->port,
            'username' => $this->username,
            'password' => $this->password === null ? null : '[redacted]',
            'privateKey' => $this->privateKey === null ? null : '[redacted]',
            'passphrase' => $this->passphrase === null ? null : '[redacted]',
            'hostKey' => $this->hostKey,
            'resolvedAddress' => $this->resolvedAddress,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('SSH tunnel settings contain secrets and must not be serialized.');
    }
}
