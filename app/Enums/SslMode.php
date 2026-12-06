<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Engine-neutral TLS modes. Each driver maps them to its own options
 * (e.g. PostgreSQL sslmode, MySQL PDO::MYSQL_ATTR_SSL_*, SQL Server Encrypt/TrustServerCertificate).
 */
enum SslMode: string
{
    case Disable = 'disable';
    case Prefer = 'prefer';
    case Require = 'require';
    /** Encrypt and verify the server certificate chain against the CA. */
    case VerifyCa = 'verify_ca';
    /** Like VerifyCa and also verify the server hostname. */
    case VerifyFull = 'verify_full';

    public function verifiesHostname(): bool
    {
        return $this === self::VerifyFull;
    }
}
