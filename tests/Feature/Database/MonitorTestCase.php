<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Contracts\Network\HostResolverInterface;
use App\Data\Database\ConnectionLimits;
use App\Data\Database\Monitor\ServerSession;
use App\Data\Database\Monitor\SessionList;
use App\Enums\DatabaseType;
use App\Enums\Role;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Database\ConnectionPolicy;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Database\DatabaseConnectionRegistry;
use App\Services\Database\DriverRegistry;
use App\Support\Database\ErrorMessageSanitizer;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Psr\Log\NullLogger;
use Tests\Fixtures\Drivers\FakeDriver;
use Tests\Fixtures\Drivers\FakeMySqlDriver;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\TestCase;

/**
 * The server monitor against the scripted fake driver, on a DBA's connected profile.
 * Real engines: tests/Integration/Drivers/ServerMonitorIntegration.
 */
abstract class MonitorTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected ConnectionProfile $profile;

    protected function setUp(): void
    {
        parent::setUp();
        FakeDriver::reset();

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

        $this->user = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->profile = ConnectionProfile::factory()->for($this->user)->create();
        $this->connect($this->user);
    }

    protected function connect(User $user): void
    {
        $this->app->make(DatabaseConnectionRegistry::class)->markConnected($user->id, $this->profile, '10.11.0-MariaDB', false);
    }

    protected function sessions(ServerSession ...$sessions): void
    {
        FakeDriver::$sessions = new SessionList(array_values($sessions));
    }

    protected function serverSession(string $id, ?string $query = 'SELECT 1', bool $active = true, ?int $seconds = 5, bool $system = false, bool $own = false, string $host = '10.0.0.4'): ServerSession
    {
        return new ServerSession($id, $id, 'app', $host, 'shop', 'php', $active ? 'executing' : 'idle', $active, $seconds, [], $query, $system, $own);
    }
}
