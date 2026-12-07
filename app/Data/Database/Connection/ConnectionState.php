<?php

declare(strict_types=1);

namespace App\Data\Database\Connection;

use App\Enums\ConnectionStatus;
use DateTimeImmutable;

/**
 * The user-facing connection status of a saved profile. Contains no secrets.
 */
final readonly class ConnectionState
{
    public function __construct(
        public ConnectionStatus $status,
        public ?DateTimeImmutable $connectedAt = null,
        public ?DateTimeImmutable $lastActivityAt = null,
        public ?string $serverVersion = null,
        public bool $encrypted = false,
    ) {}

    public static function disconnected(): self
    {
        return new self(ConnectionStatus::Disconnected);
    }

    public function isConnected(): bool
    {
        return $this->status === ConnectionStatus::Connected;
    }

    /**
     * @return array{status: string, connectedAt: string|null, lastActivityAt: string|null, serverVersion: string|null, encrypted: bool}
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'connectedAt' => $this->connectedAt?->format(DATE_ATOM),
            'lastActivityAt' => $this->lastActivityAt?->format(DATE_ATOM),
            'serverVersion' => $this->serverVersion,
            'encrypted' => $this->encrypted,
        ];
    }
}
