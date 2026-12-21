<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Contracts\Network\HostResolverInterface;
use App\Data\Backup\BackupLimits;
use App\Data\Database\ConnectionLimits;
use App\Data\Database\Metadata\TableInfo;
use App\Enums\Backup\BackupContent;
use App\Enums\Backup\BackupKind;
use App\Enums\Backup\BackupStatus;
use App\Enums\DatabaseType;
use App\Enums\Role;
use App\Models\ConnectionProfile;
use App\Models\DatabaseBackup;
use App\Models\User;
use App\Services\Backup\BackupStorage;
use App\Services\Backup\BackupStrategyFactory;
use App\Services\Database\ConnectionPolicy;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Database\DriverRegistry;
use App\Support\Database\ErrorMessageSanitizer;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Psr\Log\NullLogger;
use Tests\Fixtures\Backup\FakeBackupStrategy;
use Tests\Fixtures\Drivers\FakeDriver;
use Tests\Fixtures\Drivers\FakeMySqlDriver;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\TestCase;

/**
 * Backups against the scripted fake driver and FakeBackupStrategy (for MySQL), with
 * backup files in a temporary folder. Real engines: tests/Integration/Backups.
 */
abstract class BackupTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected ConnectionProfile $profile;

    protected FakeBackupStrategy $strategy;

    protected string $root;

    protected int|float|false $free = PHP_INT_MAX;

    protected function setUp(): void
    {
        parent::setUp();
        FakeDriver::reset();
        FakeDriver::$databases = ['shop', 'crm'];
        FakeDriver::$tables = [new TableInfo('orders'), new TableInfo('customers')];

        $registry = new DriverRegistry($this->app);
        $registry->register(DatabaseType::MySQL, FakeMySqlDriver::class);
        $resolver = new class implements HostResolverInterface
        {
            public function resolve(string $host): array
            {
                return ['203.0.113.10'];
            }
        };
        $this->app->instance(DatabaseConnectionManager::class, new DatabaseConnectionManager(
            $registry,
            new CallbackExtensionInspector(static fn (): bool => true),
            new ConnectionPolicy($resolver, ['allow_loopback' => false, 'allow_private' => true], []),
            $this->app->make(Dispatcher::class),
            new ErrorMessageSanitizer,
            new NullLogger,
            new ConnectionLimits(connectTimeoutMax: 20, queryTimeoutMax: 120, defaultMaxRows: 500, hardMaxRows: 2000, pingAfterIdleSeconds: 30),
            'test-key',
        ));

        $this->root = storage_path('framework/testing/dbstudio_it_backups_'.bin2hex(random_bytes(3)));
        $this->limits();
        $this->strategy = new FakeBackupStrategy;
        $this->app->make(BackupStrategyFactory::class)->use(DatabaseType::MySQL, $this->strategy);

        $this->user = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->profile = ConnectionProfile::factory()->for($this->user)->create();
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->root);
        parent::tearDown();
    }

    protected function limits(mixed ...$limits): void
    {
        $limits = new BackupLimits(...$limits + ['minFreeBytes' => 100, 'progressSeconds' => 0.0]);
        $this->app->instance(BackupLimits::class, $limits);
        $this->app->instance(BackupStorage::class, new BackupStorage($limits, new Filesystem, $this->root, fn (): int|float|false => $this->free));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function backup(array $attributes = []): DatabaseBackup
    {
        $backup = new DatabaseBackup;
        $backup->forceFill($attributes + [
            'connection_profile_id' => $this->profile->id,
            'connection_name' => $this->profile->name,
            'created_by' => $this->user->id,
            'engine' => DatabaseType::MySQL,
            'database' => 'shop',
            'content' => BackupContent::Both,
            'kind' => BackupKind::Manual,
            'status' => BackupStatus::Queued,
        ])->save();

        return $backup->refresh();
    }

    /**
     * @return list<string>
     */
    protected function files(): array
    {
        return array_map('basename', glob($this->root.DIRECTORY_SEPARATOR.'*') ?: []);
    }
}
