<?php

declare(strict_types=1);

namespace App\Data\Database\Connection;

use App\Enums\DatabaseType;
use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use SensitiveParameter;

/**
 * Decrypted settings for ONE database connection, passed from the
 * DatabaseConnectionManager to a driver.
 *
 * Secret handling:
 * - the password is private and only reachable through password();
 * - var_dump()/dd() and json_encode() show it redacted;
 * - serialize() is refused so it can never end up in a queue payload, cache or
 *   session. Background jobs receive the saved connection id and rebuild the config.
 *
 * Immutable: with*() methods return modified copies.
 */
final class ConnectionConfig implements JsonSerializable
{
    /**
     * @param  string  $id  Stable identifier, e.g. "profile:12" for a saved profile or "adhoc:<uuid>" for an unsaved test.
     * @param  string|null  $filePath  Database file for file-based engines (SQLite); must pass ConnectionPolicy.
     * @param  array<string, scalar|null>  $options  Additional engine parameters. Drivers MUST honour only
     *                                               a documented allow-list and never pass them to the DSN verbatim.
     * @param  string|null  $resolvedAddress  IP validated by ConnectionPolicy; set by the manager, not by callers.
     */
    public function __construct(
        public readonly string $id,
        public readonly DatabaseType $type,
        public readonly ?string $host = null,
        public readonly ?int $port = null,
        public readonly ?string $username = null,
        #[SensitiveParameter] private readonly ?string $password = null,
        public readonly ?string $database = null,
        public readonly ?string $filePath = null,
        public readonly int $connectTimeoutSeconds = 10,
        public readonly int $queryTimeoutSeconds = 30,
        public readonly ?SslConfig $ssl = null,
        public readonly ?SshTunnelConfig $ssh = null,
        public readonly array $options = [],
        public readonly ?string $resolvedAddress = null,
        public readonly ?TunnelEndpoint $tunnel = null,
    ) {
        if (trim($id) === '') {
            throw new InvalidArgumentException('A connection id is required.');
        }

        if ($port !== null && ($port < 1 || $port > 65535)) {
            throw new InvalidArgumentException('Port must be between 1 and 65535.');
        }

        if ($connectTimeoutSeconds < 1 || $queryTimeoutSeconds < 1) {
            throw new InvalidArgumentException('Timeouts must be at least one second.');
        }
    }

    public function password(): ?string
    {
        return $this->password;
    }

    /**
     * Port to use: the explicit one or the engine default.
     */
    public function effectivePort(): ?int
    {
        return $this->port ?? $this->type->defaultPort();
    }

    /**
     * Host the driver should connect to. Using the address that ConnectionPolicy validated
     * closes the DNS-rebinding window between the check and the connection. When TLS
     * verifies the hostname, the original name is needed for certificate matching.
     * Through an SSH tunnel, the tunnel's local end.
     */
    public function connectHost(): ?string
    {
        if ($this->tunnel !== null) {
            return $this->tunnel->address;
        }

        if ($this->resolvedAddress === null || $this->ssl?->mode->verifiesHostname() === true) {
            return $this->host;
        }

        return $this->resolvedAddress;
    }

    /**
     * Port the driver should connect to: the tunnel's local port, else the database's.
     */
    public function connectPort(): ?int
    {
        return $this->tunnel !== null ? $this->tunnel->port : $this->effectivePort();
    }

    public function withSsh(?SshTunnelConfig $ssh): self
    {
        return $this->copy(['ssh' => $ssh]);
    }

    public function withSsl(?SslConfig $ssl): self
    {
        return $this->copy(['ssl' => $ssl]);
    }

    public function withTunnel(?TunnelEndpoint $tunnel): self
    {
        return $this->copy(['tunnel' => $tunnel]);
    }

    public function withDatabase(?string $database): self
    {
        return $this->copy(['database' => $database]);
    }

    public function withResolvedAddress(?string $address): self
    {
        return $this->copy(['resolvedAddress' => $address]);
    }

    public function withFilePath(?string $filePath): self
    {
        return $this->copy(['filePath' => $filePath]);
    }

    public function withTimeouts(int $connectSeconds, int $querySeconds): self
    {
        return $this->copy(['connectTimeoutSeconds' => $connectSeconds, 'queryTimeoutSeconds' => $querySeconds]);
    }

    /**
     * Keyed hash of every setting, including secrets, used to detect that a cached
     * connection was opened with different settings. Not reversible without APP_KEY.
     */
    public function fingerprint(string $key): string
    {
        return hash_hmac('sha256', (string) json_encode([
            $this->id, $this->type->value, $this->host, $this->port, $this->username, $this->password,
            $this->database, $this->filePath, $this->connectTimeoutSeconds, $this->queryTimeoutSeconds,
            $this->ssl?->mode->value, $this->ssl?->ca(), $this->ssl?->cert(), $this->ssl?->key(), $this->ssh?->__debugInfo(), $this->ssh?->password(), $this->ssh?->privateKey(),
            $this->ssh?->passphrase(), $this->options, $this->resolvedAddress,
        ]), $key);
    }

    /**
     * Safe representation for logs and debugging; secrets are redacted.
     *
     * @return array<string, mixed>
     */
    public function toRedactedArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'host' => $this->host,
            'port' => $this->port,
            'username' => $this->username,
            'password' => $this->password === null ? null : '[redacted]',
            'database' => $this->database,
            'filePath' => $this->filePath,
            'connectTimeoutSeconds' => $this->connectTimeoutSeconds,
            'queryTimeoutSeconds' => $this->queryTimeoutSeconds,
            'ssl' => $this->ssl?->mode->value,
            'ssh' => $this->ssh?->__debugInfo(),
            'options' => $this->options,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toRedactedArray();
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return $this->toRedactedArray();
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('Connection settings contain secrets and must not be serialized. Pass the connection id instead.');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function copy(array $overrides): self
    {
        $values = [
            'id' => $this->id,
            'type' => $this->type,
            'host' => $this->host,
            'port' => $this->port,
            'username' => $this->username,
            'password' => $this->password,
            'database' => $this->database,
            'filePath' => $this->filePath,
            'connectTimeoutSeconds' => $this->connectTimeoutSeconds,
            'queryTimeoutSeconds' => $this->queryTimeoutSeconds,
            'ssl' => $this->ssl,
            'ssh' => $this->ssh,
            'options' => $this->options,
            'resolvedAddress' => $this->resolvedAddress,
            'tunnel' => $this->tunnel,
            ...$overrides,
        ];

        return new self(...$values);
    }
}
