<?php

declare(strict_types=1);

namespace App\Data\Database\Connection;

use Carbon\CarbonImmutable;

/**
 * What the dialog may show about a stored certificate: never its content.
 */
final readonly class CertificateInfo
{
    public function __construct(
        public string $subject,
        public string $issuer,
        public CarbonImmutable $expiresAt,
        public string $sha256,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self((string) ($data['subject'] ?? ''), (string) ($data['issuer'] ?? ''), CarbonImmutable::parse((string) ($data['expiresAt'] ?? 'now')), (string) ($data['sha256'] ?? ''));
    }

    /**
     * @return array{subject: string, issuer: string, expiresAt: string, sha256: string}
     */
    public function toArray(): array
    {
        return ['subject' => $this->subject, 'issuer' => $this->issuer, 'expiresAt' => $this->expiresAt->toAtomString(), 'sha256' => $this->sha256];
    }
}
