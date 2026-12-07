<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/**
 * A driver method that needs an open connection was called before connect() or after disconnect().
 */
class NotConnectedException extends DatabaseConnectionException
{
    public function errorCode(): string
    {
        return 'not_connected';
    }
}
