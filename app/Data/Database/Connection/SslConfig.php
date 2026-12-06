<?php

declare(strict_types=1);

namespace App\Data\Database\Connection;

use App\Enums\SslMode;

/**
 * TLS settings. Certificate paths point to files managed by the server (uploaded
 * certificates are stored outside the web root from Phase 8); never user-typed paths.
 */
final readonly class SslConfig
{
    public function __construct(
        public SslMode $mode = SslMode::Prefer,
        public ?string $caCertificatePath = null,
        public ?string $clientCertificatePath = null,
        public ?string $clientKeyPath = null,
    ) {}

    public function enabled(): bool
    {
        return $this->mode !== SslMode::Disable;
    }
}
