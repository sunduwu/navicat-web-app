<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\DatabaseType;
use App\Services\Database\DriverRegistry;
use App\Services\Database\EngineCatalog;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

class DatabaseDriverServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(DriverRegistry::class, function (Application $app): DriverRegistry {
            $registry = new DriverRegistry($app);

            /** @var array<string, class-string> $drivers */
            $drivers = (array) $app->make('config')->get('database-drivers.drivers', []);

            foreach ($drivers as $type => $driverClass) {
                $registry->register(DatabaseType::from($type), $driverClass);
            }

            return $registry;
        });

        $this->app->singleton(EngineCatalog::class, fn (Application $app): EngineCatalog => new EngineCatalog(
            $app->make(DriverRegistry::class),
        ));
    }
}
