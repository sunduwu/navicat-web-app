<?php

declare(strict_types=1);

namespace App\Contracts\Database;

use App\Enums\DatabaseType;
use App\Exceptions\Database\DriverNotRegisteredException;
use App\Exceptions\Database\InvalidDriverException;

/**
 * Builds engine drivers. Implemented by DriverRegistry (config-driven); services depend
 * on this interface so tests and future factories (e.g. pooled drivers) can replace it.
 */
interface DatabaseDriverFactory
{
    public function has(DatabaseType $type): bool;

    /**
     * A fresh, unconnected driver. Never shared between connections.
     *
     * @throws DriverNotRegisteredException
     * @throws InvalidDriverException
     */
    public function make(DatabaseType $type): DatabaseDriverInterface;

    /**
     * @return list<DatabaseType>
     */
    public function registeredTypes(): array;
}
