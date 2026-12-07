<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

use App\Enums\DatabaseType;

class DriverNotRegisteredException extends DriverUnavailableException
{
    public static function for(DatabaseType $type): self
    {
        return new self(sprintf('No driver is registered for %s.', $type->label()));
    }

    public function errorCode(): string
    {
        return 'driver_unavailable';
    }
}
