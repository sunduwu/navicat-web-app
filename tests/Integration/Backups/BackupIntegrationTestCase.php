<?php

declare(strict_types=1);

namespace Tests\Integration\Backups;

use App\Contracts\Backup\BackupStrategy;
use App\Contracts\Database\DatabaseDriverInterface;
use App\Data\Backup\BackupContext;
use App\Data\Backup\RestoreContext;
use App\Data\Backup\RestoreOutcome;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupContent;
use App\Enums\DatabaseType;
use App\Services\Backup\BackupProgress;
use App\Services\Backup\BackupStrategyFactory;
use App\Services\Database\DatabaseConnectionManager;
use Illuminate\Filesystem\Filesystem;
use Tests\TestCase;
use Throwable;

/**
 * Backups and restores against a REAL server with the real tools (.env.testing). Only
 * databases named dbstudio_it_backup_* are created and dropped.
 */
abstract class BackupIntegrationTestCase extends TestCase
{
    /** @var list<string> */
    private array $created = [];

    protected string $work;

    abstract protected function type(): DatabaseType;

    abstract protected function envPrefix(): string;

    /** @return list<string> env keys that must be set (tool paths) */
    abstract protected function requiredTools(): array;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->requiredTools() as $key) {
            if (($this->env($key) ?? '') === '') {
                $this->markTestSkipped($key.' is not set in .env.testing.');
            }
        }
        if (! extension_loaded($this->type()->requiredExtension())) {
            $this->markTestSkipped($this->type()->requiredExtension().' is not loaded.');
        }
        $this->work = storage_path('framework/testing/dbstudio_it_backup_'.bin2hex(random_bytes(3)));
        mkdir($this->work, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as $database) {
            if (str_starts_with($database, 'dbstudio_it_backup_')) {
                try {
                    $this->dropDatabase($database);
                } catch (Throwable) {
                    // Left for the next run's cleanup.
                }
            }
        }
        $this->app->make(DatabaseConnectionManager::class)->disconnectAll();
        (new Filesystem)->deleteDirectory($this->work);
        parent::tearDown();
    }

    abstract protected function dropDatabase(string $name): void;

    protected function env(string $key): ?string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        return is_string($value) ? $value : null;
    }

    protected function config(?string $database = null, ?string $password = null): ConnectionConfig
    {
        $prefix = $this->envPrefix();
        $host = $this->env($prefix.'_HOST');
        if ($host === null || $host === '') {
            $this->markTestSkipped($prefix.'_HOST is not set in .env.testing.');
        }

        return new ConnectionConfig(
            id: 'profile:it-backup',
            type: $this->type(),
            host: $host,
            port: (int) ($this->env($prefix.'_PORT') ?: $this->type()->defaultPort()),
            username: (string) $this->env($prefix.'_USERNAME'),
            password: $password ?? (string) ($this->env($prefix.'_PASSWORD') ?? ''),
            database: $database,
            connectTimeoutSeconds: 5,
            queryTimeoutSeconds: 30,
        );
    }

    protected function strategy(): BackupStrategy
    {
        return $this->app->make(BackupStrategyFactory::class)->for($this->type());
    }

    protected function driver(?string $database): DatabaseDriverInterface
    {
        return $this->app->make(DatabaseConnectionManager::class)->connection($this->config($database));
    }

    protected function newDatabase(string $label): string
    {
        $name = 'dbstudio_it_backup_'.$label.'_'.bin2hex(random_bytes(3));
        $this->strategy()->createDatabase($this->config(), $name);
        $this->created[] = $name;

        return $name;
    }

    protected function progress(): BackupProgress
    {
        return new BackupProgress(static function (): void {}, static fn (): bool => false);
    }

    /**
     * @param  list<string>  $tables
     */
    protected function backUp(string $database, BackupContent $content, array $tables = []): string
    {
        $path = $this->work.DIRECTORY_SEPARATOR.bin2hex(random_bytes(4)).'.part';
        $this->strategy()->backup(
            new BackupContext($this->config($database), $database, array_map(fn (string $name): TableReference => $this->reference($name), $tables), $content, null),
            $path,
            $this->progress(),
        );
        $this->assertGreaterThan(0, (int) filesize($path));

        return $path;
    }

    protected function reference(string $name): TableReference
    {
        return new TableReference($name);
    }

    /**
     * @param  list<string>  $tables
     */
    protected function restoreInto(string $file, string $database, BackupContent $content, array $tables = [], bool $keepOwners = false, bool $original = false): RestoreOutcome
    {
        return $this->strategy()->restore(
            new RestoreContext($this->config($database), $database, $content, array_map(fn (string $name): TableReference => $this->reference($name), $tables), $keepOwners, $this->type(), $original),
            $file,
            $this->progress(),
        );
    }

    protected function scalar(string $database, string $sql): mixed
    {
        return $this->driver($database)->executeQuery($sql)->rows[0][0] ?? null;
    }

    /**
     * @return array{tables: list<string>, routines: list<string>, triggers: list<string>}
     */
    protected function objects(string $database, ?string $schema = null): array
    {
        $driver = $this->driver($database);
        $names = static function (array $items): array {
            $names = array_map(static fn (object $item): string => (property_exists($item, 'name') ? (string) $item->name : '').(property_exists($item, 'kind') ? ':'.$item->kind->value : ''), $items);
            sort($names);

            return $names;
        };

        return [
            'tables' => $names($driver->getTables($database, $schema)),
            'routines' => $names($driver->getRoutines($database, $schema)),
            'triggers' => $names($driver->getTriggers($database, $schema)),
        ];
    }
}
