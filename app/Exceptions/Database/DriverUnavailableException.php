<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

use App\Enums\DatabaseType;

/**
 * The engine cannot be used on this server: no driver is registered, or the PHP
 * extension it needs is not loaded.
 */
class DriverUnavailableException extends DatabaseDriverException
{
    public static function missingExtension(DatabaseType $type): self
    {
        return new self(sprintf(
            '%s connections are unavailable: the PHP extension "%s" is not loaded on the server.',
            $type->label(),
            $type->requiredExtension(),
        ));
    }

    public function errorCode(): string
    {
        return 'driver_unavailable';
    }
}
