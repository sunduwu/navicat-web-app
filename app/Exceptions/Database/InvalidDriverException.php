<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

use App\Contracts\Database\DatabaseDriverInterface;

class InvalidDriverException extends DatabaseDriverException
{
    public static function notADriver(string $class): self
    {
        return new self(sprintf('[%s] must implement %s.', $class, DatabaseDriverInterface::class));
    }

    public static function typeMismatch(string $class, string $expected, string $actual): self
    {
        return new self(sprintf('[%s] reports type [%s] but was registered for [%s].', $class, $actual, $expected));
    }
}
