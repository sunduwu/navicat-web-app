<?php

declare(strict_types=1);

namespace Tests\Feature\Connections;

use App\Contracts\System\ExtensionInspector;
use App\Enums\DatabaseType;
use App\Enums\Role;
use App\Enums\SslMode;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Database\ConnectionConfigFactory;
use App\Services\Database\EngineCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Psr\Log\NullLogger;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\Fixtures\Tls\TestCertificates;
use Tests\TestCase;

/**
 * Uploaded TLS certificates: stored encrypted, described, never returned.
 */
class ConnectionCertificatesTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{string, array<string, mixed>}> */
    private array $logged = [];

    /** @var array{cert: string, key: string, keyObject: \OpenSSLAsymmetricKey} */
    private array $ca;

    /** @var array{cert: string, key: string, keyObject: \OpenSSLAsymmetricKey} */
    private array $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(ExtensionInspector::class, new CallbackExtensionInspector(static fn (): bool => true));
        $this->ca = TestCertificates::ca();
        $this->client = TestCertificates::signed($this->ca, 'dbstudio');

        $logger = new class($this->logged) extends NullLogger
        {
            /**
             * @param  list<array{string, array<string, mixed>}>  $entries
             */
            public function __construct(private array &$entries) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->entries[] = [(string) $message, $context];
            }
        };
        Log::shouldReceive('channel')->andReturn($logger);
        Log::shouldReceive('error', 'warning', 'info', 'debug', 'notice', 'critical')->andReturnNull();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'TLS PostgreSQL',
            'type' => 'pgsql',
            'host' => 'db.example.com',
            'port' => 5432,
            'username' => 'app',
            'password' => 'pw-123456',
            'database' => 'shop',
            'ssl_mode' => 'require',
        ];
    }

    private function dba(): User
    {
        return User::factory()->role(Role::DatabaseAdministrator)->create();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function create(User $user, array $overrides = []): int
    {
        return (int) $this->actingAs($user)->postJson('/api/connections', $this->payload($overrides + [
            'ssl_ca' => $this->ca['cert'],
            'ssl_cert' => $this->client['cert'],
            'ssl_key' => $this->client['key'],
        ]))->assertCreated()->json('data.id');
    }

    private function assertNoSecrets(string $haystack): void
    {
        foreach (['BEGIN CERTIFICATE', 'PRIVATE KEY', 'END CERTIFICATE'] as $needle) {
            $this->assertStringNotContainsString($needle, $haystack);
        }
    }

    public function test_certificates_are_stored_encrypted_and_only_described(): void
    {
        $user = $this->dba();
        $response = $this->actingAs($user)->postJson('/api/connections', $this->payload([
            'ssl_ca' => $this->ca['cert'],
            'ssl_cert' => $this->client['cert'],
            'ssl_key' => $this->client['key'],
        ]))->assertCreated();

        $this->assertNoSecrets($response->getContent() ?: '');
        $response->assertJsonPath('data.ssl.ca.subject', 'CN=DB Studio Test CA')
            ->assertJsonPath('data.ssl.cert.subject', 'CN=dbstudio')
            ->assertJsonPath('data.ssl.hasKey', true);

        $row = (array) DB::table('connection_profiles')->first();
        $this->assertNoSecrets((string) json_encode($row));
        $this->assertNotNull($row['ssl_ca']);

        $profile = ConnectionProfile::query()->findOrFail((int) $response->json('data.id'));
        $ssl = $this->app->make(ConnectionConfigFactory::class)->fromProfile($profile)->ssl;
        $this->assertSame([$this->ca['cert'], $this->client['cert'], $this->client['key']], [$ssl?->ca(), $ssl?->cert(), $ssl?->key()]);
        $this->assertNoSecrets(print_r($ssl, true));
        $this->assertNoSecrets((string) json_encode($this->logged));
    }

    public function test_absent_fields_keep_null_removes_and_a_value_replaces(): void
    {
        $user = $this->dba();
        $id = $this->create($user);

        // Absent: kept.
        $this->actingAs($user)->putJson("/api/connections/{$id}", $this->payload())->assertOk()
            ->assertJsonPath('data.ssl.ca.subject', 'CN=DB Studio Test CA')
            ->assertJsonPath('data.ssl.hasKey', true);

        // Replaced.
        $other = TestCertificates::ca('Other CA');
        $this->actingAs($user)->putJson("/api/connections/{$id}", $this->payload(['ssl_ca' => $other['cert']]))->assertOk()
            ->assertJsonPath('data.ssl.ca.subject', 'CN=Other CA');

        // Removed: a key without its certificate is removed with it only when asked.
        $this->actingAs($user)->putJson("/api/connections/{$id}", $this->payload(['ssl_ca' => null, 'ssl_cert' => null, 'ssl_key' => null]))->assertOk()
            ->assertJsonPath('data.ssl.ca', null)
            ->assertJsonPath('data.ssl.cert', null)
            ->assertJsonPath('data.ssl.hasKey', false);

        $row = (array) DB::table('connection_profiles')->find($id);
        $this->assertSame([null, null, null], [$row['ssl_ca'], $row['ssl_cert'], $row['ssl_key']]);
    }

    public function test_invalid_values_are_refused_by_field(): void
    {
        $user = $this->dba();
        $other = TestCertificates::signed($this->ca, 'other');

        $this->actingAs($user)->postJson('/api/connections', $this->payload(['ssl_ca' => 'garbage']))
            ->assertUnprocessable()->assertJsonValidationErrors(['ssl_ca']);
        $this->actingAs($user)->postJson('/api/connections', $this->payload(['ssl_cert' => $this->client['cert'], 'ssl_key' => $other['key']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['ssl_key']);
        $this->actingAs($user)->postJson('/api/connections', $this->payload(['ssl_key' => TestCertificates::encryptedKey()]))
            ->assertUnprocessable()->assertJsonValidationErrors(['ssl_key']);
        $this->actingAs($user)->postJson('/api/connections', $this->payload(['type' => 'sqlite', 'host' => null, 'port' => null, 'username' => null, 'password' => null, 'database' => null, 'file_path' => 'a.sqlite', 'ssl_mode' => 'disable', 'ssl_ca' => $this->ca['cert']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['ssl_ca']);

        $this->assertSame(0, ConnectionProfile::query()->count());
    }

    public function test_a_new_key_must_match_the_stored_certificate(): void
    {
        $user = $this->dba();
        $id = $this->create($user);
        $other = TestCertificates::signed($this->ca, 'other');

        $this->actingAs($user)->putJson("/api/connections/{$id}", $this->payload(['ssl_key' => $other['key']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['ssl_key']);
    }

    public function test_changes_are_audited_without_content(): void
    {
        $user = $this->dba();
        $id = $this->create($user);
        $this->actingAs($user)->putJson("/api/connections/{$id}", $this->payload(['ssl_ca' => null]))->assertOk();

        $updated = array_values(array_filter($this->logged, static fn (array $entry): bool => $entry[0] === 'connection.updated'));
        $this->assertCount(1, $updated);
        $this->assertSame('ssl_ca', $updated[0][1]['certificates_changed']);
        $this->assertNoSecrets((string) json_encode($this->logged));
    }

    public function test_duplicates_copy_and_deletes_remove_them(): void
    {
        $user = $this->dba();
        $id = $this->create($user);

        $copy = $this->actingAs($user)->postJson("/api/connections/{$id}/duplicate")->assertCreated()
            ->assertJsonPath('data.ssl.hasKey', true)
            ->assertJsonPath('data.ssl.ca.subject', 'CN=DB Studio Test CA');
        $this->assertNoSecrets($copy->getContent() ?: '');

        $this->actingAs($user)->deleteJson("/api/connections/{$id}")->assertSuccessful();
        $this->assertNull(DB::table('connection_profiles')->find($id));
    }

    public function test_verify_modes_need_a_ca_certificate(): void
    {
        $user = $this->dba();

        $this->actingAs($user)->postJson('/api/connections', $this->payload(['ssl_mode' => 'verify_ca']))
            ->assertUnprocessable()->assertJsonValidationErrors(['ssl_ca']);
        $this->actingAs($user)->postJson('/api/connections', $this->payload(['ssl_mode' => 'verify_full', 'ssl_ca' => $this->ca['cert']]))
            ->assertCreated();

        // A stored CA counts; removing it in the same request does not.
        $id = $this->create($user, ['name' => 'Second']);
        $this->actingAs($user)->putJson("/api/connections/{$id}", $this->payload(['name' => 'Second', 'ssl_mode' => 'verify_ca']))->assertOk();
        $this->actingAs($user)->putJson("/api/connections/{$id}", $this->payload(['name' => 'Second', 'ssl_mode' => 'verify_ca', 'ssl_ca' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors(['ssl_ca']);

        // Testing unsaved settings of a stored profile uses its CA; another user's does not count.
        $this->actingAs($user)->postJson('/api/connections/test', $this->payload(['ssl_mode' => 'verify_ca', 'connection_id' => $id]))
            ->assertJsonMissingValidationErrors(['ssl_ca']);
        $this->actingAs($this->dba())->postJson('/api/connections/test', $this->payload(['ssl_mode' => 'verify_ca', 'connection_id' => $id]))
            ->assertUnprocessable()->assertJsonValidationErrors(['ssl_ca']);
    }

    public function test_each_engine_offers_its_own_modes_and_files(): void
    {
        $user = $this->dba();
        $mysql = ['type' => 'mysql', 'port' => 3306];

        // mysqlnd always checks the host name when it verifies: no verify_ca.
        $this->actingAs($user)->postJson('/api/connections', $this->payload($mysql + ['ssl_mode' => 'verify_ca', 'ssl_ca' => $this->ca['cert']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['ssl_mode']);
        $this->actingAs($user)->postJson('/api/connections', $this->payload($mysql + ['ssl_mode' => 'verify_full', 'ssl_ca' => $this->ca['cert']]))
            ->assertCreated();
        $this->actingAs($user)->postJson('/api/connections', $this->payload(['name' => 'S', 'type' => 'sqlsrv', 'port' => 1433, 'ssl_mode' => 'require', 'ssl_ca' => $this->ca['cert']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['ssl_ca']);

        $engines = collect($this->app->make(EngineCatalog::class)->all())->keyBy('type');
        $this->assertSame(['disable', 'prefer', 'require', 'verify_ca', 'verify_full'], $engines['pgsql']['sslModes']);
        $this->assertSame(['disable', 'prefer', 'require', 'verify_full'], $engines['mysql']['sslModes']);
        $this->assertSame(['disable', 'require', 'verify_full'], $engines['sqlsrv']['sslModes']);
        $this->assertSame(['disable'], $engines['sqlite']['sslModes']);
        $this->assertTrue($engines['mariadb']['sslFiles']);
        $this->assertFalse($engines['sqlsrv']['sslFiles']);
        $this->assertTrue($engines['mariadb']['queryExport']);
        $this->assertFalse($engines['sqlsrv']['queryExport'], 'SQL Server cannot run a query read-only.');
    }

    public function test_a_new_sql_server_profile_defaults_to_require(): void
    {
        $payload = $this->payload(['name' => 'S', 'type' => 'sqlsrv', 'port' => 1433]);
        unset($payload['ssl_mode']);

        $this->actingAs($this->dba())->postJson('/api/connections', $payload)
            ->assertCreated()->assertJsonPath('data.sslMode', 'require');
        $this->assertSame(SslMode::Require, DatabaseType::SQLServer->defaultSslMode());
        $this->assertSame(SslMode::Prefer, DatabaseType::PostgreSQL->defaultSslMode());
        $this->assertSame(SslMode::Disable, DatabaseType::SQLite->defaultSslMode());
    }

    public function test_testing_unsaved_settings_uses_the_stored_certificates(): void
    {
        $user = $this->dba();
        $id = $this->create($user);
        $profile = ConnectionProfile::query()->findOrFail($id);

        $config = $this->app->make(ConnectionConfigFactory::class)->fromInput('adhoc:x', ['type' => 'pgsql', 'host' => 'db.example.com', 'ssl_mode' => 'require'], null, [], $profile);
        $this->assertSame($this->ca['cert'], $config->ssl?->ca());

        $removed = $this->app->make(ConnectionConfigFactory::class)->fromInput('adhoc:x', ['type' => 'pgsql', 'host' => 'db.example.com', 'ssl_mode' => 'require'], null, ['ssl_ca' => null], $profile);
        $this->assertNull($removed->ssl?->ca());
        $this->assertSame($this->client['key'], $removed->ssl?->key());
    }
}
