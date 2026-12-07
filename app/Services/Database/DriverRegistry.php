<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Contracts\Database\DatabaseDriverFactory;
use App\Contracts\Database\DatabaseDriverInterface;
use App\Enums\DatabaseType;
use App\Exceptions\Database\DriverNotRegisteredException;
use App\Exceptions\Database\InvalidDriverException;
use Illuminate\Contracts\Container\Container;

/**
 * Maps database engines to their driver implementations.
 *
 * New engines are added by implementing DatabaseDriverInterface and registering the
 * class in config/database-drivers.php — no other code needs to change (open/closed).
 */
final class DriverRegistry implements DatabaseDriverFactory
{
    /**
     * @var array<string, class-string<DatabaseDriverInterface>>
     */
    private array $drivers = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  class-string  $driverClass
     *
     * @throws InvalidDriverException
     */
    public function register(DatabaseType $type, string $driverClass): void
    {
        if (! is_subclass_of($driverClass, DatabaseDriverInterface::class)) {
            throw InvalidDriverException::notADriver($driverClass);
        }

        $this->drivers[$type->value] = $driverClass;
    }

    public function has(DatabaseType $type): bool
    {
        return isset($this->drivers[$type->value]);
    }

    /**
     * Build a fresh, unconnected driver instance for the given engine.
     *
     * @throws DriverNotRegisteredException
     * @throws InvalidDriverException
     */
    public function make(DatabaseType $type): DatabaseDriverInterface
    {
        $driverClass = $this->drivers[$type->value] ?? throw DriverNotRegisteredException::for($type);

        /** @var DatabaseDriverInterface $driver */
        $driver = $this->container->make($driverClass);

        if ($driver->type() !== $type) {
            throw InvalidDriverException::typeMismatch($driverClass, $type->value, $driver->type()->value);
        }

        return $driver;
    }

    /**
     * @return list<DatabaseType>
     */
    public function registeredTypes(): array
    {
        return array_values(array_filter(
            DatabaseType::cases(),
            fn (DatabaseType $type): bool => $this->has($type),
        ));
    }
}
