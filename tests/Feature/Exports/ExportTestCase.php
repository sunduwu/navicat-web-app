<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Contracts\Network\HostResolverInterface;
use App\Contracts\System\ExtensionInspector;
use App\Data\Database\ConnectionLimits;
use App\Data\Export\ExportLimits;
use App\Enums\DatabaseType;
use App\Enums\Role;
use App\Models\ConnectionProfile;
use App\Models\DataExport;
use App\Models\User;
use App\Services\Database\ConnectionPolicy;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Database\DriverRegistry;
use App\Support\Database\ErrorMessageSanitizer;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Psr\Log\NullLogger;
use Tests\Fixtures\Drivers\FakeDriver;
use Tests\Fixtures\Drivers\FakeMySqlDriver;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\TestCase;

/**
 * Exports against the scripted fake driver and a temporary exports disk. Real engines:
 * tests/Integration/Exports.
 */
abstract class ExportTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected ConnectionProfile $profile;

    protected function setUp(): void
    {
        parent::setUp();
        FakeDriver::reset();
        Storage::fake('exports');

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

        $this->limits();
        $this->user = User::factory()->role(Role::Developer)->create();
        $this->profile = ConnectionProfile::factory()->for($this->user)->create();
    }

    protected function limits(mixed ...$limits): void
    {
        $this->app->instance(ExportLimits::class, new ExportLimits(...$limits + ['minFreeBytes' => 1]));
    }

    /**
     * @param  list<string>  $loaded
     */
    protected function extensions(array $loaded): void
    {
        $this->app->instance(ExtensionInspector::class, new CallbackExtensionInspector(static fn (string $name): bool => in_array($name, $loaded, true)));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function export(array $attributes = []): DataExport
    {
        return DataExport::factory()->create($attributes + [
            'user_id' => $this->user->id,
            'connection_profile_id' => $this->profile->id,
        ]);
    }

    /**
     * @return list<string>
     */
    protected function files(): array
    {
        return array_values(array_map('strval', Storage::disk('exports')->allFiles()));
    }
}
