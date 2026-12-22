<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Database\DatabaseDriverFactory;
use App\Contracts\Network\HostResolverInterface;
use App\Contracts\System\ExtensionInspector;
use App\Data\Backup\BackupLimits;
use App\Data\Database\ConnectionLimits;
use App\Data\Database\Editor\EditorLimits;
use App\Data\Database\Records\DataLimits;
use App\Data\Export\ExportLimits;
use App\Data\Import\ImportLimits;
use App\Enums\DatabaseType;
use App\Services\Audit\AuditLogger;
use App\Services\Backup\BackupStorage;
use App\Services\Backup\BackupStrategyFactory;
use App\Services\Backup\BackupTools;
use App\Services\Backup\Strategies\CockroachDbBackupStrategy;
use App\Services\Backup\Strategies\MySqlBackupStrategy;
use App\Services\Backup\Strategies\PostgreSqlBackupStrategy;
use App\Services\Backup\Strategies\SqliteBackupStrategy;
use App\Services\Database\ConnectionConfigFactory;
use App\Services\Database\ConnectionPolicy;
use App\Services\Database\CredentialEncryptionService;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Database\DatabaseConnectionRegistry;
use App\Services\Database\DriverRegistry;
use App\Services\Database\EngineCatalog;
use App\Services\Database\MetadataCache;
use App\Services\Database\QueryRunRegistry;
use App\Services\Database\ServerMonitorService;
use App\Services\Database\Ssh\SshHostKeyScanner;
use App\Services\Database\Ssh\SshTunnelFactory;
use App\Services\Export\ExportWorkerMonitor;
use App\Support\Database\ErrorMessageSanitizer;
use App\Support\Network\DnsHostResolver;
use App\Support\System\RuntimeExtensionInspector;
use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Log\LogManager;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobPopping;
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

        $this->app->singleton(DatabaseDriverFactory::class, fn (Application $app): DatabaseDriverFactory => $app->make(DriverRegistry::class));
        $this->app->singleton(ExtensionInspector::class, RuntimeExtensionInspector::class);

        $this->app->singleton(EngineCatalog::class, fn (Application $app): EngineCatalog => new EngineCatalog(
            $app->make(DatabaseDriverFactory::class),
            $app->make(ExtensionInspector::class),
            (bool) $this->config($app)->get('database-connections.ssh.enabled', true)
                && SshTunnelFactory::usableBinary((string) $this->config($app)->get('database-connections.ssh.binary')),
            $app->make(BackupTools::class),
        ));

        // Phase 9B: the configured backup tools. "--version" is read at most once an hour
        // per tool file (it runs on every workspace page load otherwise).
        $this->app->singleton(BackupTools::class, fn (Application $app): BackupTools => new BackupTools(
            (array) $this->config($app)->get('backups.tools', []),
            static fn (string $path): ?string => $app->make(CacheRepository::class)->remember(
                'backups:tool-version:'.sha1($path.'|'.(string) @filemtime($path)),
                3600,
                static fn (): ?string => BackupTools::runVersion($path),
            ),
        ));
        $this->app->singleton(BackupLimits::class, fn (Application $app): BackupLimits => BackupLimits::fromConfig((array) $this->config($app)->get('backups', [])));
        $this->app->singleton(BackupStrategyFactory::class);
        $this->app->when([MySqlBackupStrategy::class, PostgreSqlBackupStrategy::class, SqliteBackupStrategy::class, CockroachDbBackupStrategy::class])
            ->needs('$timeoutSeconds')
            ->give(fn (Application $app): int => $app->make(BackupLimits::class)->timeoutSeconds);
        $this->app->singleton(BackupStorage::class, fn (Application $app): BackupStorage => new BackupStorage(
            $app->make(BackupLimits::class),
            $app->make(Filesystem::class),
            (string) $this->config($app)->get('backups.path', storage_path('app/backups')),
        ));

        // Phase 9C: keys the fingerprints of the queries the server monitor shows.
        $this->app->when(ServerMonitorService::class)->needs('$key')->give(fn (Application $app): string => (string) $this->config($app)->get('app.key'));

        $this->app->singleton(HostResolverInterface::class, DnsHostResolver::class);

        $this->app->singleton(ConnectionPolicy::class, function (Application $app): ConnectionPolicy {
            $config = $this->config($app);

            /** @var array{allow_loopback?: bool, allow_private?: bool, allowed_cidrs?: list<string>, blocked_cidrs?: list<string>, allowed_ports?: list<int>} $network */
            $network = (array) $config->get('database-connections.network', []);

            /** @var list<string> $sqlitePaths */
            $sqlitePaths = (array) $config->get('database-connections.sqlite.allowed_paths', []);

            $sshPorts = array_values(array_filter(array_map('intval', (array) $config->get('database-connections.ssh.allowed_ports', []))));

            return new ConnectionPolicy(
                $app->make(HostResolverInterface::class),
                $network,
                $sqlitePaths,
                $this->applicationDatabaseFiles($config),
                $sshPorts !== [] ? $sshPorts : array_values(array_unique([22, ...($network['allowed_ports'] ?? [])])),
            );
        });

        // Scoped: one instance per request / queue job / Octane request, so connections
        // are never shared across users and are released when the scope ends.
        $this->app->scoped(DatabaseConnectionManager::class, function (Application $app): DatabaseConnectionManager {
            $config = $this->config($app);

            /** @var array<string, mixed> $settings */
            $settings = (array) $config->get('database-connections', []);

            return new DatabaseConnectionManager(
                $app->make(DatabaseDriverFactory::class),
                $app->make(ExtensionInspector::class),
                $app->make(ConnectionPolicy::class),
                $app->make(Dispatcher::class),
                new ErrorMessageSanitizer,
                $app->make(LoggerInterface::class),
                ConnectionLimits::fromConfig($settings),
                (string) $config->get('app.key'),
                null,
                $app->make(SshTunnelFactory::class),
                (bool) $config->get('database-connections.ssh.enabled', true),
            );
        });

        $this->app->singleton(SshTunnelFactory::class, fn (Application $app): SshTunnelFactory => new SshTunnelFactory(
            (string) $this->config($app)->get('database-connections.ssh.binary'),
            self::sshRuntimeDirectory(),
            resource_path('ssh'),
            self::askpassPhp((string) $this->config($app)->get('database-connections.ssh.php_binary', '')),
            (int) $this->config($app)->get('database-connections.ssh.start_timeout_seconds', 15),
        ));

        $this->app->singleton(SshHostKeyScanner::class, fn (Application $app): SshHostKeyScanner => new SshHostKeyScanner(
            (string) $this->config($app)->get('database-connections.ssh.binary'),
            self::sshRuntimeDirectory(),
        ));

        $this->app->singleton(CredentialEncryptionService::class, function (Application $app): CredentialEncryptionService {
            $config = $this->config($app);

            /** @var list<string> $previous */
            $previous = (array) $config->get('database-connections.credentials.previous_keys', []);

            return new CredentialEncryptionService((string) $config->get('database-connections.credentials.key'), $previous);
        });

        $this->app->singleton(ConnectionConfigFactory::class, function (Application $app): ConnectionConfigFactory {
            /** @var list<string> $directories */
            $directories = (array) $this->config($app)->get('database-connections.sqlite.allowed_paths', []);

            return new ConnectionConfigFactory($directories);
        });

        $this->app->singleton(DatabaseConnectionRegistry::class, fn (Application $app): DatabaseConnectionRegistry => new DatabaseConnectionRegistry(
            $app->make(CacheRepository::class),
            (int) $this->config($app)->get('database-connections.session_idle_minutes', 60),
        ));

        $this->app->singleton(MetadataCache::class, fn (Application $app): MetadataCache => new MetadataCache(
            $app->make(CacheRepository::class),
            $app->make(DatabaseConnectionRegistry::class),
            (int) $this->config($app)->get('database-connections.metadata_cache_seconds', 300),
        ));

        $this->app->singleton(EditorLimits::class, fn (Application $app): EditorLimits => EditorLimits::fromConfig(
            (array) $this->config($app)->get('database-connections.editor', []),
        ));

        $this->app->singleton(DataLimits::class, fn (Application $app): DataLimits => DataLimits::fromConfig(
            (array) $this->config($app)->get('database-connections.data', []),
        ));

        $this->app->singleton(ExportLimits::class, fn (Application $app): ExportLimits => ExportLimits::fromConfig(
            (array) $this->config($app)->get('database-connections.exports', []),
        ));

        $this->app->singleton(ImportLimits::class, fn (Application $app): ImportLimits => ImportLimits::fromConfig(
            (array) $this->config($app)->get('database-connections.imports', []),
        ));

        $this->app->singleton(QueryRunRegistry::class, fn (Application $app): QueryRunRegistry => new QueryRunRegistry(
            $app->make(CacheRepository::class),
        ));

        $this->app->bind(AuditLogger::class, fn (Application $app): AuditLogger => new AuditLogger(
            $app->make(LogManager::class)->channel('audit'),
            $app->bound('request') ? $app->make(Request::class) : null,
        ));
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

        // An export worker shows that it is there each time it looks for a job.
        $this->app->make(Dispatcher::class)->listen(JobPopping::class, function (JobPopping $event): void {
            if ($event->connectionName === ExportWorkerMonitor::QUEUE_CONNECTION) {
                $this->app->make(ExportWorkerMonitor::class)->beat();
            }
        });

        // Logging out ends every database session of the user.
        $this->app->make(Dispatcher::class)->listen(Logout::class, function (Logout $event): void {
            $id = $event->user->getAuthIdentifier();

            if (is_int($id)) {
                $this->app->make(DatabaseConnectionRegistry::class)->forgetUser($id);
            }
        });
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

    private static function sshRuntimeDirectory(): string
    {
        return storage_path('app'.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'ssh');
    }

    /**
     * The PHP CLI that runs the askpass helper: the configured one, else this PHP when it
     * is the CLI, else the php next to it (a web server SAPI is not a CLI).
     */
    private static function askpassPhp(string $configured): string
    {
        if ($configured !== '') {
            return $configured;
        }

        $cli = PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php';

        if (strtolower(basename(PHP_BINARY)) === $cli) {
            return PHP_BINARY;
        }

        foreach ([dirname(PHP_BINARY), PHP_BINDIR] as $directory) {
            if (is_file($directory.DIRECTORY_SEPARATOR.$cli)) {
                return $directory.DIRECTORY_SEPARATOR.$cli;
            }
        }

        return PHP_BINARY;
    }
}
