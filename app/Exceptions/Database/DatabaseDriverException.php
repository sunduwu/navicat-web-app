<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

use RuntimeException;

/**
 * Base exception for all database-driver failures.
 *
 * Messages must be safe to show to the user: drivers pass engine messages through
 * ErrorMessageSanitizer before throwing, so credentials and DSNs never leak. The
 * original engine exception may be attached as $previous for server-side logging only.
 */
class DatabaseDriverException extends RuntimeException
{
    /**
     * Stable machine-readable category used by the API and UI.
     */
    public function errorCode(): string
    {
        return 'driver_error';
    }
}
