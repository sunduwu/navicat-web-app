<?php

declare(strict_types=1);

namespace Tests\Feature\Explorer;

use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\Role;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Database\DatabaseConnectionRegistry;
use App\Services\Database\ExplorerCatalog;
use App\Services\Database\MetadataCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Authorization, validation, connected-state and cache rules of /api/connections/{id}/explorer/*.
 * No database server is contacted here (see tests/Integration/Explorer for that).
 */
class ExplorerApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private ConnectionProfile $profile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->role(Role::ReadOnly)->create();
        $this->profile = ConnectionProfile::factory()->for($this->user)->create();
    }

    private function url(string $endpoint, ?ConnectionProfile $profile = null): string
    {
        return sprintf('/api/connections/%d/explorer/%s', ($profile ?? $this->profile)->id, $endpoint);
    }

    private function markConnected(): void
    {
        $this->app->make(DatabaseConnectionRegistry::class)->markConnected($this->user->id, $this->profile, '10.1.21-MariaDB', false);
    }

    /**
     * @param  array<mixed>  $data
     * @param  list<string|null>  $key
     */
    private function seedCache(array $key, array $data): void
    {
        $this->app->make(MetadataCache::class)->remember($this->user->id, $this->profile, $key, true, static fn (): array => $data);
    }

    public function test_guests_are_rejected(): void
    {
        $this->getJson($this->url('databases'))->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_other_users_connections_are_not_found(): void
    {
        $other = User::factory()->role(Role::DatabaseAdministrator)->create();

        foreach (['databases', 'schemas?database=shop', 'objects?database=shop', 'structure?database=shop&table=t'] as $endpoint) {
            $this->actingAs($other)->getJson($this->url($endpoint))->assertNotFound();
        }
    }

    public function test_metadata_requires_a_connected_profile(): void
    {
        $this->actingAs($this->user)
            ->getJson($this->url('databases'))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'not_connected');
    }

    public function test_cached_metadata_is_served_while_connected_but_never_after_disconnecting(): void
    {
        $this->markConnected();
        $this->seedCache(['databases'], [['name' => 'shop', 'isSystem' => false, 'charset' => null, 'collation' => null, 'sizeBytes' => null]]);

        // db.example.com is never contacted: the answer comes from the cache.
        $this->actingAs($this->user)->getJson($this->url('databases'))->assertOk()->assertJsonPath('data.0.name', 'shop');

        $this->app->make(DatabaseConnectionRegistry::class)->markDisconnected($this->user->id, $this->profile->id);

        $this->getJson($this->url('databases'))->assertStatus(409)->assertJsonPath('error.code', 'not_connected');
    }

    public function test_cache_is_flushed_per_profile_and_keyed_by_settings(): void
    {
        $cache = $this->app->make(MetadataCache::class);
        $calls = 0;
        $resolve = static function () use (&$calls): array {
            $calls++;

            return ['n' => $calls];
        };

        $this->assertSame(['n' => 1], $cache->remember($this->user->id, $this->profile, ['databases'], false, $resolve));
        $this->assertSame(['n' => 1], $cache->remember($this->user->id, $this->profile, ['databases'], false, $resolve), 'Second read is cached.');
        $this->assertSame(['n' => 2], $cache->remember($this->user->id, $this->profile, ['databases'], true, $resolve), 'Refresh bypasses the cache.');

        $cache->flush($this->user->id, $this->profile->id);
        $this->assertSame(['n' => 3], $cache->remember($this->user->id, $this->profile, ['databases'], false, $resolve), 'Flush invalidates.');

        $this->profile->forceFill(['host' => 'other.example.com'])->save();
        $this->assertSame(['n' => 4], $cache->remember($this->user->id, $this->profile, ['databases'], false, $resolve), 'New settings, new key.');

        $other = User::factory()->create();
        $this->assertSame(['n' => 5], $cache->remember($other->id, $this->profile, ['databases'], false, $resolve), 'Never shared between users.');
    }

    public function test_refresh_flushes_the_cached_metadata_of_the_connection(): void
    {
        $this->markConnected();
        $this->seedCache(['databases'], [['name' => 'cached']]);

        $this->actingAs($this->user)->getJson($this->url('databases'))->assertJsonPath('data.0.name', 'cached');
        $this->postJson($this->url('refresh'))->assertNoContent();

        $calls = 0;
        $this->app->make(MetadataCache::class)->remember($this->user->id, $this->profile, ['databases'], false, static function () use (&$calls): array {
            $calls++;

            return [];
        });
        $this->assertSame(1, $calls, 'The cached entry is gone after a refresh.');

        $other = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->actingAs($other)->postJson($this->url('refresh'))->assertNotFound();
    }

    public function test_engines_without_schemas_return_no_schemas_without_a_query(): void
    {
        $this->markConnected();

        $this->actingAs($this->user)->getJson($this->url('schemas?database=shop'))->assertOk()->assertExactJson(['data' => []]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidRequests(): array
    {
        return [
            'objects without database' => ['objects', 'database'],
            'structure without table' => ['structure?database=shop', 'table'],
            'control character' => ['objects?database=sh%00op', 'database'],
            'too long' => ['objects?database='.str_repeat('a', 129), 'database'],
            'table on objects' => ['objects?database=shop&table=x', 'table'],
            'database on databases' => ['databases?database=shop', 'database'],
            'definition without type' => ['definition?database=shop&name=x', 'type'],
            'definition of a table' => ['definition?database=shop&type=table&name=x', 'type'],
            'trigger without table' => ['definition?database=shop&type=trigger&name=x', 'table'],
            'routine with a table' => ['definition?database=shop&type=procedure&name=x&table=t', 'table'],
            'definition without name' => ['definition?database=shop&type=function', 'name'],
            'name on objects' => ['objects?database=shop&name=x', 'name'],
            'search without query' => ['search?database=shop', 'q'],
            'blank search' => ['search?database=shop&q=%20%20', 'q'],
            'query on objects' => ['objects?database=shop&q=x', 'q'],
        ];
    }

    #[DataProvider('invalidRequests')]
    public function test_invalid_parameters_are_rejected(string $endpoint, string $field): void
    {
        $this->markConnected();

        $this->actingAs($this->user)->getJson($this->url($endpoint))->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public function test_metadata_requests_are_rate_limited(): void
    {
        config(['database-connections.metadata_requests_per_minute' => 2]);
        $this->markConnected();
        $this->seedCache(['databases'], []);

        $this->actingAs($this->user);
        $this->getJson($this->url('databases'))->assertOk();
        $this->getJson($this->url('databases'))->assertOk();
        $this->getJson($this->url('databases'))->assertStatus(429);
    }

    public function test_object_searches_have_their_own_tighter_rate_limit(): void
    {
        config(['database-connections.metadata_searches_per_minute' => 1]);
        $this->markConnected();
        foreach (['objects', 'routines', 'triggers'] as $list) {
            $this->seedCache([$list, 'shop', null], []);
        }

        $this->actingAs($this->user);
        $this->getJson($this->url('search?database=shop&q=a'))->assertOk();
        $this->getJson($this->url('search?database=shop&q=a'))->assertStatus(429);
        // Browsing is not affected by the search budget.
        $this->getJson($this->url('objects?database=shop'))->assertOk();
    }

    public function test_connections_report_whether_the_engine_has_schemas(): void
    {
        $this->actingAs($this->user)->getJson('/api/connections')->assertOk()->assertJsonPath('data.0.supportsSchemas', false);
    }

    public function test_search_matches_every_object_kind_case_insensitively(): void
    {
        $this->markConnected();
        $this->seedCache(['objects', 'shop', null], [
            ['name' => 'Orders', 'schema' => null, 'kind' => 'table', 'comment' => null, 'rowEstimate' => null, 'engine' => null],
            ['name' => 'customers', 'schema' => null, 'kind' => 'table', 'comment' => null, 'rowEstimate' => null, 'engine' => null],
        ]);
        $this->seedCache(['routines', 'shop', null], [
            ['name' => 'close_order', 'schema' => null, 'kind' => 'procedure', 'specificName' => 'close_order', 'arguments' => 'IN id int', 'returnType' => null, 'language' => 'SQL', 'comment' => null],
        ]);
        $this->seedCache(['triggers', 'shop', null], [
            ['name' => 'orders_audit', 'schema' => null, 'table' => 'Orders', 'timing' => 'AFTER', 'events' => ['UPDATE'], 'enabled' => null],
        ]);

        $this->actingAs($this->user)->getJson($this->url('search?database=shop&q=ORDER'))
            ->assertOk()
            ->assertJsonPath('data.truncated', false)
            ->assertJsonPath('data.results', [
                ['type' => 'table', 'name' => 'Orders', 'schema' => null, 'table' => null, 'specificName' => null, 'detail' => null],
                ['type' => 'procedure', 'name' => 'close_order', 'schema' => null, 'table' => null, 'specificName' => 'close_order', 'detail' => 'IN id int'],
                ['type' => 'trigger', 'name' => 'orders_audit', 'schema' => null, 'table' => 'Orders', 'specificName' => null, 'detail' => 'Orders'],
            ]);
    }

    public function test_search_results_are_capped(): void
    {
        $this->markConnected();
        $tables = array_map(static fn (int $i): array => [
            'name' => "t{$i}", 'schema' => null, 'kind' => 'table', 'comment' => null, 'rowEstimate' => null, 'engine' => null,
        ], range(1, ExplorerCatalog::SEARCH_LIMIT + 5));
        $this->seedCache(['objects', 'shop', null], $tables);
        $this->seedCache(['routines', 'shop', null], []);
        $this->seedCache(['triggers', 'shop', null], []);

        $response = $this->actingAs($this->user)->getJson($this->url('search?database=shop&q=t'))->assertOk();

        $this->assertTrue($response->json('data.truncated'));
        $this->assertCount(ExplorerCatalog::SEARCH_LIMIT, (array) $response->json('data.results'));
    }

    public function test_definitions_are_served_from_the_cache_and_missing_objects_are_not_found(): void
    {
        $this->markConnected();
        $this->seedCache(['definition', 'shop', null, 'procedure', null, 'close_order'], ['definition' => 'CREATE PROCEDURE close_order() BEGIN END']);
        $this->seedCache(['definition', 'shop', null, 'function', null, 'secret'], ['definition' => null]);
        $this->seedCache(['definition', 'shop', null, 'trigger', 'orders', 'gone'], ['missing' => true]);

        $this->actingAs($this->user);
        $this->getJson($this->url('definition?database=shop&type=procedure&name=close_order'))
            ->assertOk()->assertJsonPath('data.definition', 'CREATE PROCEDURE close_order() BEGIN END');
        // Exists, but the account may not read the body.
        $this->getJson($this->url('definition?database=shop&type=function&name=secret'))->assertOk()->assertJsonPath('data.definition', null);
        $this->getJson($this->url('definition?database=shop&type=trigger&table=orders&name=gone'))
            ->assertNotFound()->assertJsonPath('error.code', 'object_not_found');
    }

    public function test_connections_list_the_object_groups_of_their_engine(): void
    {
        $this->actingAs($this->user)->getJson('/api/connections')
            ->assertOk()
            ->assertJsonPath('data.0.objectTypes', array_map(
                static fn (DatabaseObjectType $type): string => $type->value,
                $this->profile->type->explorerObjectTypes(),
            ));
        $this->assertSame(['table', 'view', 'trigger'], array_map(static fn (DatabaseObjectType $type): string => $type->value, DatabaseType::SQLite->explorerObjectTypes()));
        $this->assertSame(
            ['table', 'view', 'materialized_view', 'procedure', 'function', 'trigger'],
            array_map(static fn (DatabaseObjectType $type): string => $type->value, DatabaseType::PostgreSQL->explorerObjectTypes()),
        );
    }
}
