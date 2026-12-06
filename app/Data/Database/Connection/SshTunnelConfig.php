<?php

declare(strict_types=1);

namespace App\Data\Database\Connection;

use LogicException;
use SensitiveParameter;

/**
 * SSH tunnel settings. Tunnelling itself is implemented in Phase 8; until then the
 * DatabaseConnectionManager rejects configurations that enable it.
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
    ) {}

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
