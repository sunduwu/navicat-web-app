<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Data\Database\Connection\CertificateInfo;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Reads uploaded PEM certificates and keys before they are stored. Messages never
 * contain the value.
 */
final class CertificateInspector
{
    public const MAX_BYTES = 65536;

    public function certificate(#[SensitiveParameter] string $pem): CertificateInfo
    {
        $this->assertSize($pem);
        $certificate = str_contains($pem, '-----BEGIN CERTIFICATE-----') ? @openssl_x509_read($pem) : false;
        $info = $certificate === false ? false : openssl_x509_parse($certificate);
        self::clearErrors();

        if ($certificate === false || ! is_array($info)) {
            throw new InvalidArgumentException('This is not a PEM certificate (-----BEGIN CERTIFICATE-----).');
        }

        return new CertificateInfo(
            self::name($info['subject'] ?? []),
            self::name($info['issuer'] ?? []),
            CarbonImmutable::createFromTimestampUTC((int) ($info['validTo_time_t'] ?? 0)),
            (string) openssl_x509_fingerprint($certificate, 'sha256'),
        );
    }

    /**
     * @param  string|null  $certificatePem  The client certificate the key goes with, if any.
     */
    public function assertKey(#[SensitiveParameter] string $pem, #[SensitiveParameter] ?string $certificatePem): void
    {
        $this->assertSize($pem);

        if (preg_match('/-----BEGIN ENCRYPTED PRIVATE KEY-----|Proc-Type:\s*4,ENCRYPTED/', $pem) === 1) {
            throw new InvalidArgumentException('A key protected by a passphrase is not supported.');
        }

        $key = preg_match('/-----BEGIN (?:RSA |EC )?PRIVATE KEY-----/', $pem) === 1 ? @openssl_pkey_get_private($pem) : false;
        $matches = $key !== false && ($certificatePem === null || @openssl_x509_check_private_key($certificatePem, $key));
        self::clearErrors();

        if ($key === false) {
            throw new InvalidArgumentException('This is not a PEM private key (-----BEGIN PRIVATE KEY-----).');
        }

        if (! $matches) {
            throw new InvalidArgumentException('This key does not belong to the client certificate.');
        }
    }

    private function assertSize(string $pem): void
    {
        if (strlen($pem) > self::MAX_BYTES) {
            throw new InvalidArgumentException('The file is larger than 64 KB.');
        }
    }

    /**
     * @param  array<string, string|list<string>>|mixed  $parts
     */
    private static function name(mixed $parts): string
    {
        if (! is_array($parts)) {
            return '';
        }

        $names = [];

        foreach ($parts as $field => $value) {
            foreach ((array) $value as $one) {
                $names[] = $field.'='.$one;
            }
        }

        return implode(', ', $names);
    }

    private static function clearErrors(): void
    {
        while (openssl_error_string() !== false) {
            // OpenSSL keeps errors per thread: do not leave them for the next caller.
        }
    }
}
