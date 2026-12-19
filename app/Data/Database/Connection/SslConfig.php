<?php

declare(strict_types=1);

namespace App\Data\Database\Connection;

use App\Enums\SslMode;
use LogicException;
use SensitiveParameter;

/**
 * TLS settings: the mode and the uploaded PEM files (content, not paths). Drivers get
 * file paths only for the duration of a connect, through Drivers\Pdo\TlsFiles.
 */
final class SslConfig
{
    public function __construct(
        public readonly SslMode $mode = SslMode::Prefer,
        #[SensitiveParameter] private readonly ?string $ca = null,
        #[SensitiveParameter] private readonly ?string $cert = null,
        #[SensitiveParameter] private readonly ?string $key = null,
    ) {}

    /** The same files with another mode. */
    public function withMode(SslMode $mode): self
    {
        return new self($mode, $this->ca, $this->cert, $this->key);
    }

    public function enabled(): bool
    {
        return $this->mode !== SslMode::Disable;
    }

    public function ca(): ?string
    {
        return $this->ca;
    }

    public function cert(): ?string
    {
        return $this->cert;
    }

    public function key(): ?string
    {
        return $this->key;
    }

    public function hasFiles(): bool
    {
        return $this->ca !== null || $this->cert !== null || $this->key !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'mode' => $this->mode,
            'ca' => $this->ca === null ? null : '[redacted]',
            'cert' => $this->cert === null ? null : '[redacted]',
            'key' => $this->key === null ? null : '[redacted]',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('TLS settings contain keys and must not be serialized.');
    }
}
