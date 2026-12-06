<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/**
 * The server rejected the supplied credentials.
 */
class AuthenticationFailedException extends DatabaseDriverException
{
    public function errorCode(): string
    {
        return 'authentication_failed';
    }
}
