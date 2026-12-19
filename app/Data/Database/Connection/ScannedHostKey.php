<?php

declare(strict_types=1);

namespace App\Data\Database\Connection;

use InvalidArgumentException;

/**
 * A public host key as an SSH server presented it, and its SHA-256 fingerprint in the
 * form ssh-keygen -l prints ("SHA256:…", base64 without padding).
 */
final class ScannedHostKey
{
    private const ALGORITHMS = ['ssh-ed25519', 'ecdsa-sha2-nistp256', 'ecdsa-sha2-nistp384', 'ecdsa-sha2-nistp521', 'ssh-rsa'];

    public function __construct(
        public readonly string $keyLine,
        public readonly string $algorithm,
        public readonly string $fingerprint,
    ) {}

    /**
     * @throws InvalidArgumentException When the line is not "<algorithm> <base64 blob>".
     */
    public static function fromLine(string $line): self
    {
        $parts = preg_split('/\s+/', trim($line)) ?: [];
        [$algorithm, $blob] = count($parts) >= 2 ? [$parts[0], $parts[1]] : ['', ''];
        $bytes = base64_decode($blob, true);

        if (! in_array($algorithm, self::ALGORITHMS, true) || $bytes === false || strlen($bytes) < 16) {
            throw new InvalidArgumentException('Not a public host key.');
        }

        return new self($algorithm.' '.$blob, $algorithm, 'SHA256:'.rtrim(base64_encode(hash('sha256', $bytes, true)), '='));
    }

    /**
     * @return array{algorithm: string, fingerprint: string}
     */
    public function toArray(): array
    {
        return ['algorithm' => $this->algorithm, 'fingerprint' => $this->fingerprint];
    }
}
