<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/**
 * The connection target is refused by the server's ConnectionPolicy
 * (SSRF protection, network allow-list, SQLite path restrictions).
 */
class ConnectionNotAllowedException extends DatabaseConnectionException
{
    public function errorCode(): string
    {
        return 'connection_not_allowed';
    }
}
