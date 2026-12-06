<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Enums\DatabaseType;
use App\Exceptions\Database\DriverNotRegisteredException;
use App\Exceptions\Database\InvalidDriverException;
use App\Services\Database\DriverRegistry;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\Fixtures\Drivers\FakeSqliteDriver;

class DriverRegistryTest extends TestCase
{
    private DriverRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = new DriverRegistry(new Container);
    }

    public function test_it_starts_empty(): void
    {
        $this->assertSame([], $this->registry->registeredTypes());
        $this->assertFalse($this->registry->has(DatabaseType::MySQL));
    }

    public function test_making_an_unregistered_driver_throws(): void
    {
        $this->expectException(DriverNotRegisteredException::class);
        $this->expectExceptionMessage('No driver is registered for PostgreSQL.');

        $this->registry->make(DatabaseType::PostgreSQL);
    }

    public function test_only_driver_implementations_can_be_registered(): void
    {
        $this->expectException(InvalidDriverException::class);

        $this->registry->register(DatabaseType::MySQL, stdClass::class);
    }

    public function test_it_builds_a_fresh_instance_per_call(): void
    {
        $this->registry->register(DatabaseType::SQLite, FakeSqliteDriver::class);

        $first = $this->registry->make(DatabaseType::SQLite);
        $second = $this->registry->make(DatabaseType::SQLite);

        $this->assertInstanceOf(FakeSqliteDriver::class, $first);
        $this->assertNotSame($first, $second);
        $this->assertSame([DatabaseType::SQLite], $this->registry->registeredTypes());
    }

    public function test_driver_type_must_match_registration(): void
    {
        $this->registry->register(DatabaseType::MySQL, FakeSqliteDriver::class);

        $this->expectException(InvalidDriverException::class);

        $this->registry->make(DatabaseType::MySQL);
    }
}
