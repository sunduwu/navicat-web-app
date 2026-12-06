<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Network\HostResolverInterface;
use App\Data\Database\ConnectionLimits;
use App\Enums\DatabaseType;
use App\Services\Database\ConnectionPolicy;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Database\DriverRegistry;
use App\Services\Database\EngineCatalog;
use App\Support\Database\ErrorMessageSanitizer;
use App\Support\Network\DnsHostResolver;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

class DatabaseDriverServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(DriverRegistry::class, function (Application $app): DriverRegistry {
            $registry = new DriverRegistry($app);

            /** @var array<string, class-string> $drivers */
            $drivers = (array) $this->config($app)->get('database-drivers.drivers', []);

            foreach ($drivers as $type => $driverClass) {
                $registry->register(DatabaseType::from($type), $driverClass);
            }

            return $registry;
        });

        $this->app->singleton(EngineCatalog::class, fn (Application $app): EngineCatalog => new EngineCatalog(
            $app->make(DriverRegistry::class),
        ));

        $this->app->singleton(HostResolverInterface::class, DnsHostResolver::class);

        $this->app->singleton(ConnectionPolicy::class, function (Application $app): ConnectionPolicy {
            $config = $this->config($app);

            /** @var array{allow_loopback?: bool, allow_private?: bool, allowed_cidrs?: list<string>, blocked_cidrs?: list<string>} $network */
            $network = (array) $config->get('database-connections.network', []);

            /** @var list<string> $sqlitePaths */
            $sqlitePaths = (array) $config->get('database-connections.sqlite.allowed_paths', []);

            return new ConnectionPolicy(
                $app->make(HostResolverInterface::class),
                $network,
                $sqlitePaths,
                $this->applicationDatabaseFiles($config),
            );
        });

        // Scoped: one instance per request / queue job / Octane request, so connections
        // are never shared across users and are released when the scope ends.
        $this->app->scoped(DatabaseConnectionManager::class, function (Application $app): DatabaseConnectionManager {
            $config = $this->config($app);

            /** @var array<string, mixed> $settings */
            $settings = (array) $config->get('database-connections', []);

            return new DatabaseConnectionManager(
                $app->make(DriverRegistry::class),
                $app->make(ConnectionPolicy::class),
                $app->make(Dispatcher::class),
                new ErrorMessageSanitizer,
                $app->make(LoggerInterface::class),
                ConnectionLimits::fromConfig($settings),
                (string) $config->get('app.key'),
            );
        });
    }

    public function boot(): void
    {
        $release = function (): void {
            if ($this->app->resolved(DatabaseConnectionManager::class)) {
                $this->app->make(DatabaseConnectionManager::class)->disconnectAll('shutdown');
            }
        };

        // End of an HTTP request, and end of every queue job (workers are long-lived).
        $this->app->terminating($release);
        $this->app->make(Dispatcher::class)->listen([JobProcessed::class, JobFailed::class], $release);
    }

    private function config(Application $app): Repository
    {
        return $app->make(Repository::class);
    }

    /**
     * SQLite files used by the application itself; users may never open them.
     *
     * @return list<string>
     */
    private function applicationDatabaseFiles(Repository $config): array
    {
        $files = [];

        foreach ((array) $config->get('database.connections', []) as $connection) {
            if (is_array($connection) && ($connection['driver'] ?? null) === 'sqlite' && is_string($connection['database'] ?? null)) {
                $files[] = $connection['database'];
            }
        }

        return $files;
    }
}
