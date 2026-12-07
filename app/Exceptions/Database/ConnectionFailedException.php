<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/**
 * The server could not be reached or refused the connection (network, TLS, unknown database…).
 */
class ConnectionFailedException extends DatabaseConnectionException
{
    public function errorCode(): string
    {
        return 'connection_failed';
    }
}
