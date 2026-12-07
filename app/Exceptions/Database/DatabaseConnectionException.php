<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/**
 * Base class for failures to establish or use a connection (as opposed to a statement
 * failing on a healthy connection, which is a QueryExecutionException).
 *
 * Subclasses: AuthenticationFailedException, ConnectionFailedException,
 * ConnectionTimeoutException, ConnectionNotAllowedException, NotConnectedException.
 */
class DatabaseConnectionException extends DatabaseDriverException
{
    public function errorCode(): string
    {
        return 'connection_error';
    }
}
