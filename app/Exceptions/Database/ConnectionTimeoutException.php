<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/**
 * Connecting or executing exceeded the configured timeout.
 */
class ConnectionTimeoutException extends DatabaseConnectionException
{
    public function errorCode(): string
    {
        return 'connection_timeout';
    }
}
