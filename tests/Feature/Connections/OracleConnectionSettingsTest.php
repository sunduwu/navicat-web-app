<?php

declare(strict_types=1);

namespace Tests\Feature\Connections;

use App\Contracts\System\ExtensionInspector;
use App\Enums\DatabaseType;
use App\Enums\Role;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Database\ConnectionConfigFactory;
use App\Services\Database\DriverRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\Drivers\FakeOracleDriver;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\TestCase;

/**
 * Oracle profiles name a service or a SID (Phase 8C, spec §1).
 */
class OracleConnectionSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(ExtensionInspector::class, new CallbackExtensionInspector(static fn (): bool => true));
        $this->app->make(DriverRegistry::class)->register(DatabaseType::Oracle, FakeOracleDriver::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Oracle HR',
            'type' => 'oracle',
            'host' => '10.0.0.5',
            'port' => 1521,
            'username' => 'hr',
            'password' => 'pw-123',
            'database' => 'ORCLPDB1',
            'ssl_mode' => 'disable',
        ];
    }

    private function dba(): User
    {
        return User::factory()->role(Role::DatabaseAdministrator)->create();
    }

    public function test_a_sid_profile_round_trips_into_the_connection_options(): void
    {
        $response = $this->actingAs($this->dba())->postJson('/api/connections', $this->payload(['database' => 'ORCL', 'oracle_connect_by' => 'sid']))
            ->assertCreated()
            ->assertJsonPath('data.oracleConnectBy', 'sid');

        $profile = ConnectionProfile::query()->findOrFail((int) $response->json('data.id'));
        $config = $this->app->make(ConnectionConfigFactory::class)->fromProfile($profile);

        $this->assertSame('ORCL', $config->database);
        $this->assertSame(['oracle_connect_by' => 'sid'], $config->options);
    }

    public function test_service_name_is_the_default(): void
    {
        $response = $this->actingAs($this->dba())->postJson('/api/connections', $this->payload())->assertCreated()
            ->assertJsonPath('data.oracleConnectBy', 'service');

        $profile = ConnectionProfile::query()->findOrFail((int) $response->json('data.id'));
        $this->assertSame(['oracle_connect_by' => 'service'], $this->app->make(ConnectionConfigFactory::class)->fromProfile($profile)->options);
    }

    public function test_connect_by_is_refused_for_other_engines(): void
    {
        $this->actingAs($this->dba())->postJson('/api/connections', $this->payload(['type' => 'pgsql', 'ssl_mode' => 'prefer', 'oracle_connect_by' => 'sid']))
            ->assertUnprocessable()->assertJsonValidationErrors('oracle_connect_by');

        $this->actingAs($this->dba())->postJson('/api/connections', $this->payload(['oracle_connect_by' => 'tns']))
            ->assertUnprocessable()->assertJsonValidationErrors('oracle_connect_by');
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function badServiceNames(): iterable
    {
        yield 'descriptor injection' => ['ORCL)(ADDRESS=(HOST=10.0.0.1)'];
        yield 'source route' => ['x (SOURCE_ROUTE=yes)'];
        yield 'equals' => ['a=b'];
        yield 'space' => ['a b'];
        yield 'starts with a digit' => ['1ORCL'];
        yield 'empty' => [null];
    }

    #[DataProvider('badServiceNames')]
    public function test_a_service_name_that_is_not_a_plain_name_is_refused(?string $name): void
    {
        $this->actingAs($this->dba())->postJson('/api/connections', $this->payload(['database' => $name]))
            ->assertUnprocessable()->assertJsonValidationErrors('database');
    }
}
