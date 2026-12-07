<?php

declare(strict_types=1);

namespace Tests\Integration\Connections;

use App\Data\Database\Metadata\TableReference;
use App\Enums\Role;
use App\Exceptions\Database\NotConnectedException;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Database\ConnectionPolicy;
use App\Services\Database\DatabaseMetadataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The connection API end to end against REAL servers: a MariaDB server
 * (DB_IT_MARIADB_* in .env.testing) and a SQLite file in the allowed directory.
 *
 * Only a dbstudio_it_* scratch database / file is created and dropped.
 */
#[Group('integration')]
class ConnectionLifecycleApiTest extends TestCase
{
    use RefreshDatabase;

    private const WRONG_PASSWORD = 'wrong-Pa55-for-it';

    private string $scratch;

    private ?string $sqliteFile = null;

    private TestHandler $appLog;

    private TestHandler $auditLog;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('pdo_mysql') || ($this->env('DB_IT_MARIADB_HOST') ?? '') === '' || ($this->env('DB_IT_MARIADB_USERNAME') ?? '') === '') {
            $this->markTestSkipped('DB_IT_MARIADB_* is not configured in .env.testing.');
        }

        $this->scratch = 'dbstudio_it_api_'.bin2hex(random_bytes(3));
        $admin = $this->admin();
        $admin->exec("CREATE DATABASE `{$this->scratch}`");
        $admin->exec("CREATE TABLE `{$this->scratch}`.customers (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL)");
        $admin->exec("CREATE TABLE `{$this->scratch}`.orders (id INT PRIMARY KEY, customer_id INT, KEY ix_customer (customer_id), CONSTRAINT fk_customer FOREIGN KEY (customer_id) REFERENCES `{$this->scratch}`.customers (id))");

        // Capture everything written to the application and audit logs.
        $this->appLog = new TestHandler;
        $logger = Log::driver();
        $this->assertInstanceOf(\Illuminate\Log\Logger::class, $logger);
        $monolog = $logger->getLogger();
        $this->assertInstanceOf(Logger::class, $monolog);
        $monolog->pushHandler($this->appLog);

        $this->auditLog = new TestHandler;
        $this->app->bind(AuditLogger::class, fn () => new AuditLogger(new Logger('audit', [$this->auditLog])));

        $this->user = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->actingAs($this->user);
    }

    protected function tearDown(): void
    {
        if (isset($this->scratch) && str_starts_with($this->scratch, 'dbstudio_it_')) {
            $this->admin()->exec("DROP DATABASE IF EXISTS `{$this->scratch}`");
        }

        if ($this->sqliteFile !== null && str_starts_with(basename($this->sqliteFile), 'dbstudio_it_')) {
            gc_collect_cycles();
            @unlink($this->sqliteFile);
        }

        parent::tearDown();
    }

    private function env(string $key): ?string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        return is_string($value) ? $value : null;
    }

    private function admin(): PDO
    {
        return new PDO(
            sprintf('mysql:host=%s;port=%d', $this->env('DB_IT_MARIADB_HOST'), (int) $this->env('DB_IT_MARIADB_PORT')),
            (string) $this->env('DB_IT_MARIADB_USERNAME'),
            (string) $this->env('DB_IT_MARIADB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function mariadbPayload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Local MariaDB',
            'type' => 'mariadb',
            'host' => $this->env('DB_IT_MARIADB_HOST'),
            'port' => (int) $this->env('DB_IT_MARIADB_PORT'),
            'username' => $this->env('DB_IT_MARIADB_USERNAME'),
            'password' => $this->env('DB_IT_MARIADB_PASSWORD'),
            'database' => $this->scratch,
            'ssl_mode' => 'prefer',
            'connect_timeout' => 5,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createProfile(array $overrides = []): int
    {
        return (int) $this->postJson('/api/connections', $this->mariadbPayload($overrides))->assertCreated()->json('data.id');
    }

    public function test_full_lifecycle_against_a_real_server(): void
    {
        $id = $this->createProfile();

        // Test (throw-away connection).
        $this->postJson("/api/connections/{$id}/test")
            ->assertOk()
            ->assertJsonPath('data.success', true)
            ->assertJsonPath('data.errorCode', null)
            ->assertJsonPath('data.serverVersion', fn (?string $v): bool => is_string($v) && stripos($v, 'mariadb') !== false);

        // Connect.
        $this->postJson("/api/connections/{$id}/connect")
            ->assertOk()
            ->assertJsonPath('data.state.status', 'connected')
            ->assertJsonPath('data.lastError', null);
        $this->getJson('/api/connections')->assertJsonPath('data.0.state.status', 'connected');

        // Metadata through the connected profile (fresh request scope → reopened lazily).
        $this->app->forgetScopedInstances();
        $profile = ConnectionProfile::query()->findOrFail($id);
        $metadata = $this->app->make(DatabaseMetadataService::class);

        $this->assertContains($this->scratch, array_map(static fn ($db): string => $db->name, $metadata->databases($this->user, $profile)));
        $this->assertSame(['customers', 'orders'], array_map(static fn ($t): string => $t->name, $metadata->tables($this->user, $profile, $this->scratch)));
        $orders = new TableReference('orders', null, $this->scratch);
        $this->assertSame(['id', 'customer_id'], array_map(static fn ($c): string => $c->name, $metadata->columns($this->user, $profile, $orders)));
        $this->assertContains('ix_customer', array_map(static fn ($i): string => $i->name, $metadata->indexes($this->user, $profile, $orders)));
        $this->assertSame('fk_customer', $metadata->foreignKeys($this->user, $profile, $orders)[0]->name);

        // Reconnect.
        $this->postJson("/api/connections/{$id}/reconnect")->assertOk()->assertJsonPath('data.state.status', 'connected');

        // Disconnect: metadata now requires connecting again.
        $this->postJson("/api/connections/{$id}/disconnect")->assertOk()->assertJsonPath('data.state.status', 'disconnected');

        try {
            $metadata->databases($this->user, $profile);
            $this->fail('Metadata must require a connected profile.');
        } catch (NotConnectedException) {
            $this->addToAssertionCount(1);
        }

        $this->assertAuditActions(['connection.created', 'connection.tested', 'connection.connected', 'connection.disconnected', 'connection.connected', 'connection.disconnected']);
    }

    public function test_editing_connection_settings_disconnects(): void
    {
        $id = $this->createProfile();
        $this->postJson("/api/connections/{$id}/connect")->assertOk();

        $this->putJson("/api/connections/{$id}", $this->mariadbPayload(['name' => 'Renamed', 'password' => null]))->assertOk()->assertJsonPath('data.state.status', 'connected');
        $this->putJson("/api/connections/{$id}", $this->mariadbPayload(['connect_timeout' => 6, 'password' => null]))->assertOk()->assertJsonPath('data.state.status', 'disconnected');
    }

    public function test_connection_state_is_per_user(): void
    {
        $id = $this->createProfile();
        $this->postJson("/api/connections/{$id}/connect")->assertOk();

        $other = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->actingAs($other)->getJson('/api/connections')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/connections/{$id}/connect")->assertNotFound();

        $this->actingAs($this->user)->getJson('/api/connections')->assertJsonPath('data.0.state.status', 'connected');
    }

    public function test_wrong_password_is_reported_safely(): void
    {
        $id = $this->createProfile(['password' => self::WRONG_PASSWORD]);

        $this->postJson("/api/connections/{$id}/test")
            ->assertOk()
            ->assertJsonPath('data.success', false)
            ->assertJsonPath('data.errorCode', 'authentication_failed');

        $response = $this->postJson("/api/connections/{$id}/connect")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'authentication_failed');

        $this->getJson('/api/connections')
            ->assertJsonPath('data.0.state.status', 'disconnected')
            ->assertJsonPath('data.0.lastError.code', 'authentication_failed');

        $this->assertStringNotContainsString(self::WRONG_PASSWORD, (string) $response->getContent());
        $this->assertNoSecretInLogs(self::WRONG_PASSWORD);
    }

    public function test_unknown_database_and_closed_port(): void
    {
        $this->postJson('/api/connections/test', $this->mariadbPayload(['database' => 'dbstudio_it_missing']))
            ->assertOk()->assertJsonPath('data.success', false)->assertJsonPath('data.errorCode', 'connection_failed');

        $this->postJson('/api/connections/test', $this->mariadbPayload(['port' => 1]))
            ->assertOk()->assertJsonPath('data.success', false)->assertJsonPath('data.errorCode', 'connection_failed');
    }

    public function test_unsaved_settings_can_be_tested_with_the_saved_password(): void
    {
        $id = $this->createProfile();

        $this->postJson('/api/connections/test', $this->mariadbPayload(['password' => null, 'connection_id' => $id]))
            ->assertOk()->assertJsonPath('data.success', true);

        // A wrong typed password overrides the saved one.
        $this->postJson('/api/connections/test', $this->mariadbPayload(['password' => self::WRONG_PASSWORD, 'connection_id' => $id]))
            ->assertOk()->assertJsonPath('data.errorCode', 'authentication_failed');
    }

    public function test_ssrf_targets_are_refused_before_any_network_io(): void
    {
        foreach (['169.254.169.254', '0.0.0.0', '224.0.0.1'] as $host) {
            $this->postJson('/api/connections/test', $this->mariadbPayload(['host' => $host]))
                ->assertOk()
                ->assertJsonPath('data.success', false)
                ->assertJsonPath('data.errorCode', 'connection_not_allowed');
        }

        $id = $this->createProfile(['host' => '169.254.169.254', 'name' => 'Metadata']);
        $this->postJson("/api/connections/{$id}/connect")->assertStatus(422)->assertJsonPath('error.code', 'connection_not_allowed');
    }

    public function test_loopback_can_be_blocked_by_configuration(): void
    {
        config()->set('database-connections.network.allow_loopback', false);
        $this->app->forgetInstance(ConnectionPolicy::class);
        $this->app->forgetScopedInstances();

        $this->postJson('/api/connections/test', $this->mariadbPayload(['host' => '127.0.0.1']))
            ->assertOk()
            ->assertJsonPath('data.errorCode', 'connection_not_allowed');
    }

    public function test_connect_timeout_through_the_api(): void
    {
        $started = microtime(true);

        $response = $this->postJson('/api/connections/test', $this->mariadbPayload(['host' => '10.255.255.1', 'connect_timeout' => 2]))->assertOk();

        $this->assertFalse($response->json('data.success'));
        $this->assertContains($response->json('data.errorCode'), ['connection_timeout', 'connection_failed']);
        $this->assertLessThan(8, microtime(true) - $started);
    }

    public function test_connect_attempts_are_rate_limited_per_user(): void
    {
        config()->set('database-connections.connect_attempts_per_minute', 3);
        $id = $this->createProfile();

        for ($i = 0; $i < 3; $i++) {
            $this->postJson("/api/connections/{$id}/test")->assertOk();
        }

        $this->postJson("/api/connections/{$id}/test")->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests');
    }

    public function test_sqlite_profile_lifecycle(): void
    {
        $name = 'dbstudio_it_api_'.bin2hex(random_bytes(3)).'.sqlite';
        $this->sqliteFile = storage_path('app/sqlite/'.$name);
        $pdo = new PDO('sqlite:'.$this->sqliteFile);
        $pdo->exec('CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT)');
        $pdo = null;

        $id = (int) $this->postJson('/api/connections', ['name' => 'Notes', 'type' => 'sqlite', 'file_path' => $name])
            ->assertCreated()->json('data.id');

        $this->postJson("/api/connections/{$id}/test")->assertOk()->assertJsonPath('data.success', true);
        $this->postJson("/api/connections/{$id}/connect")->assertOk()->assertJsonPath('data.state.status', 'connected');

        $this->app->forgetScopedInstances();
        $tables = $this->app->make(DatabaseMetadataService::class)->tables($this->user, ConnectionProfile::query()->findOrFail($id), 'main');
        $this->assertSame(['notes'], array_map(static fn ($t): string => $t->name, $tables));

        $this->postJson("/api/connections/{$id}/disconnect")->assertOk();

        // A profile pointing at a missing file is refused, and the file is not created.
        $missing = 'dbstudio_it_missing_'.bin2hex(random_bytes(3)).'.sqlite';
        $this->postJson('/api/connections/test', ['type' => 'sqlite', 'file_path' => $missing])
            ->assertOk()->assertJsonPath('data.success', false)->assertJsonPath('data.errorCode', 'connection_failed');
        $this->assertFileDoesNotExist(storage_path('app/sqlite/'.$missing));
    }

    public function test_application_database_cannot_be_opened_as_a_user_connection(): void
    {
        config()->set('database.connections.sqlite.database', storage_path('app/sqlite/dbstudio_it_appdb.sqlite'));
        touch(storage_path('app/sqlite/dbstudio_it_appdb.sqlite'));
        $this->sqliteFile = storage_path('app/sqlite/dbstudio_it_appdb.sqlite');
        $this->app->forgetInstance(ConnectionPolicy::class);
        $this->app->forgetScopedInstances();

        $this->postJson('/api/connections/test', ['type' => 'sqlite', 'file_path' => 'dbstudio_it_appdb.sqlite'])
            ->assertOk()->assertJsonPath('data.errorCode', 'connection_not_allowed');
    }

    /**
     * @param  list<string>  $expected
     */
    private function assertAuditActions(array $expected): void
    {
        $actions = array_map(static fn ($record): string => $record->message, $this->auditLog->getRecords());

        foreach ($expected as $action) {
            $this->assertContains($action, $actions);
        }

        foreach ($this->auditLog->getRecords() as $record) {
            $this->assertArrayNotHasKey('password', $record->context);
        }
    }

    private function assertNoSecretInLogs(string $secret): void
    {
        foreach ([...$this->appLog->getRecords(), ...$this->auditLog->getRecords()] as $record) {
            $this->assertStringNotContainsString($secret, $record->message.json_encode($record->context));
        }
    }
}
