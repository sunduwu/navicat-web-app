<?php

declare(strict_types=1);

namespace Tests\Feature\Schema;

use App\Contracts\Network\HostResolverInterface;
use App\Data\Database\ConnectionLimits;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Schema\ReferencingForeignKey;
use App\Data\Database\Schema\SchemaApplyResult;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\TableDefinition;
use App\Enums\DatabaseType;
use App\Enums\Role;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Database\ConnectionPolicy;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Database\DatabaseConnectionRegistry;
use App\Services\Database\DriverRegistry;
use App\Services\Database\MetadataCache;
use App\Support\Database\ErrorMessageSanitizer;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Psr\Log\NullLogger;
use Tests\Fixtures\Drivers\FakeDriver;
use Tests\Fixtures\Drivers\FakeMySqlDriver;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\TestCase;
use Tests\Unit\Database\Schema\SchemaFixtures;

/**
 * The table designer API (/api/connections/{id}/schema/*) against a scripted fake
 * driver: authorization, stale definitions, preview/apply agreement, destructive
 * actions, audit and cache. Real engines: tests/Integration/Schema.
 */
class SchemaApiTest extends TestCase
{
    use RefreshDatabase;
    use SchemaFixtures;

    private User $user;

    private ConnectionProfile $profile;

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
            new ConnectionLimits(connectTimeoutMax: 20, queryTimeoutMax: 120, defaultMaxRows: 500, hardMaxRows: 20000, pingAfterIdleSeconds: 30),
            'test-key',
        ));

        [$this->user, $this->profile] = $this->owner(Role::DatabaseAdministrator);
        FakeDriver::$definitions = ['orders' => $this->orders()];
    }

    /**
     * A connected profile of a new user with the role.
     *
     * @return array{User, ConnectionProfile}
     */
    private function owner(Role $role): array
    {
        $user = User::factory()->role($role)->create();
        $profile = ConnectionProfile::factory()->for($user)->withPassword('S3cretDbPassw0rd')->create();
        $this->app->make(DatabaseConnectionRegistry::class)->markConnected($user->id, $profile, '10.1.21-MariaDB', false);

        return [$user, $profile];
    }

    private function orders(): TableDefinition
    {
        return $this->table('orders', [
            $this->column('id', 'int', nullable: false, autoIncrement: true),
            $this->column('note', 'varchar(50)'),
        ], ['id'], database: 'shop');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return TestResponse<JsonResponse>
     */
    private function schema(string $method, string $endpoint, array $payload = [], ?User $as = null, ?ConnectionProfile $profile = null): TestResponse
    {
        $url = sprintf('/api/connections/%d/schema/%s', ($profile ?? $this->profile)->id, $endpoint);

        return $method === 'GET'
            ? $this->actingAs($as ?? $this->user)->getJson($url.'?'.http_build_query($payload + ['database' => 'shop', 'table' => 'orders']))
            : $this->actingAs($as ?? $this->user)->postJson($url, $payload + ['database' => 'shop', 'table' => 'orders']);
    }

    /**
     * The orders definition with a column added, as the designer sends it.
     *
     * @return array<string, mixed>
     */
    private function edited(): array
    {
        $definition = $this->orders()->toArray();
        $definition['columns'][] = ['name' => 'total', 'originalName' => null, 'type' => 'int', 'nullable' => true, 'default' => ['kind' => 'none', 'value' => null]];

        return ['definition' => $definition, 'baseVersion' => $this->orders()->version()];
    }

    private function planHash(): string
    {
        return $this->schema('POST', 'table/preview', $this->edited())->assertOk()->json('data.planHash');
    }

    public function test_reading_needs_use_permission_only(): void
    {
        [$reader, $profile] = $this->owner(Role::ReadOnly);
        FakeDriver::$referencing = [new ReferencingForeignKey('fk_lines_order', new TableReference('lines', null, 'shop'), ['id'])];

        $this->getJson(sprintf('/api/connections/%d/schema/table?database=shop&table=orders', $this->profile->id))->assertUnauthorized();
        $this->schema('GET', 'table', [], $reader, $profile)->assertOk()
            ->assertJsonPath('data.definition.name', 'orders')
            ->assertJsonPath('data.definition.columns.1.name', 'note')
            ->assertJsonPath('data.version', $this->orders()->version())
            ->assertJsonPath('data.info.supportsColumnOrder', true)
            ->assertJsonPath('data.referencedBy.0.name', 'fk_lines_order')
            ->assertJsonPath('data.referencedBy.0.table', 'lines');

        $this->schema('GET', 'table', ['table' => 'missing'])->assertNotFound()->assertJsonPath('error.code', 'object_not_found');
    }

    public function test_without_a_table_only_the_engine_info_is_returned(): void
    {
        $this->schema('GET', 'table', ['table' => ''])->assertOk()
            ->assertJsonPath('data.definition', null)
            ->assertJsonPath('data.version', null)
            ->assertJsonPath('data.info.types', ['int', 'varchar'])
            ->assertJsonPath('data.referencedBy', []);
    }

    public function test_preview_and_apply_need_schema_modify(): void
    {
        [$developer, $profile] = $this->owner(Role::Developer);

        $this->schema('POST', 'table/preview', $this->edited(), $developer, $profile)->assertForbidden();
        $this->schema('POST', 'table/apply', $this->edited() + ['planHash' => str_repeat('a', 64)], $developer, $profile)->assertForbidden();
        $this->schema('POST', 'table/action', ['action' => 'truncate', 'dryRun' => true], $developer, $profile)->assertForbidden();
        $this->assertSame([], FakeDriver::$appliedPlans);

        $this->schema('POST', 'table/preview', $this->edited())->assertOk()
            ->assertJsonPath('data.statements', ['ALTER orders'])
            ->assertJsonPath('data.atomic', true)
            ->assertJsonPath('data.planHash', (new SchemaChangePlan(['ALTER orders'], [], true))->hash());
        $this->assertSame([], FakeDriver::$appliedPlans, 'A preview runs nothing.');

        $this->schema('POST', 'table/apply', $this->edited() + ['planHash' => $this->planHash()])->assertOk()
            ->assertJsonPath('data.applied', ['ALTER orders'])
            ->assertJsonPath('data.version', $this->orders()->version());
        $this->assertCount(1, FakeDriver::$appliedPlans);
    }

    public function test_cannot_touch_another_users_connection(): void
    {
        [$stranger] = $this->owner(Role::DatabaseAdministrator);

        $this->schema('GET', 'table', [], $stranger)->assertNotFound();
        $this->schema('POST', 'table/preview', $this->edited(), $stranger)->assertNotFound();
        $this->schema('POST', 'table/apply', $this->edited() + ['planHash' => str_repeat('a', 64)], $stranger)->assertNotFound();
        $this->schema('POST', 'table/action', ['action' => 'drop', 'confirmName' => 'orders'], $stranger)->assertNotFound();
        $this->assertSame([], FakeDriver::$appliedPlans);
    }

    public function test_stale_base_version_is_409_schema_stale(): void
    {
        $this->schema('POST', 'table/preview', ['baseVersion' => str_repeat('0', 64)] + $this->edited())
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'schema_stale')
            ->assertJsonPath('error.message', 'The table was changed since you opened it. Reload the structure and make your changes again.');

        $this->schema('POST', 'table/apply', ['baseVersion' => str_repeat('0', 64), 'planHash' => str_repeat('a', 64)] + $this->edited())
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'schema_stale');
        $this->assertSame([], FakeDriver::$appliedPlans);
    }

    public function test_plan_hash_mismatch_is_409_preview_mismatch(): void
    {
        $this->schema('POST', 'table/apply', $this->edited() + ['planHash' => str_repeat('a', 64)])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'preview_mismatch');
        $this->assertSame([], FakeDriver::$appliedPlans);
    }

    public function test_failed_apply_returns_applied_statements_and_failed_index(): void
    {
        FakeDriver::$plan = new SchemaChangePlan(['ALTER orders ADD a', 'ALTER orders ADD b'], [], false);
        FakeDriver::$applyResult = new SchemaApplyResult(false, ['ALTER orders ADD a'], 1, 'query_failed', 'Duplicate column name', 3.0);

        $this->schema('POST', 'table/apply', $this->edited() + ['planHash' => FakeDriver::$plan->hash()])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'query_failed')
            ->assertJsonPath('error.message', 'Duplicate column name')
            ->assertJsonPath('error.details.applied', ['ALTER orders ADD a'])
            ->assertJsonPath('error.details.failedIndex', 1);
    }

    public function test_create_refuses_an_existing_name_and_reads_back_the_new_table(): void
    {
        $definition = $this->table('lines', [$this->column('id', 'int', nullable: false)], ['id'], database: 'shop')->toArray();
        $payload = ['table' => null, 'definition' => $definition];
        FakeDriver::$definitionsAfterApply = ['orders' => $this->orders(), 'lines' => $this->table('lines', [$this->column('id', 'int', nullable: false)], ['id'], database: 'shop')];

        $hash = $this->schema('POST', 'table/preview', $payload)->assertOk()->json('data.planHash');
        $this->schema('POST', 'table/apply', $payload + ['planHash' => $hash])->assertOk()
            ->assertJsonPath('data.definition.name', 'lines');

        $definition['name'] = 'orders';
        $this->schema('POST', 'table/preview', ['table' => null, 'definition' => $definition])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_definition');
    }

    public function test_drop_requires_exact_confirm_name(): void
    {
        $this->schema('POST', 'table/action', ['action' => 'drop', 'confirmName' => 'Orders'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_definition');
        $this->schema('POST', 'table/action', ['action' => 'drop'])->assertStatus(422);
        $this->assertSame([], FakeDriver::$appliedPlans);

        $this->schema('POST', 'table/action', ['action' => 'drop', 'confirmName' => 'orders', 'dryRun' => true])->assertOk()
            ->assertJsonPath('data.statements', ['DROP orders'])
            ->assertJsonPath('data.warnings.0.destructive', true);
        $this->assertSame([], FakeDriver::$appliedPlans, 'A dry run runs nothing.');

        $this->schema('POST', 'table/action', ['action' => 'drop', 'confirmName' => 'orders'])->assertOk()
            ->assertJsonPath('data.applied', ['DROP orders']);
    }

    public function test_drop_dry_run_needs_no_confirm_name(): void
    {
        // The drop dialog shows the SQL before the name is typed.
        $this->schema('POST', 'table/action', ['action' => 'drop', 'dryRun' => true])->assertOk()
            ->assertJsonPath('data.statements', ['DROP orders']);
        $this->assertSame([], FakeDriver::$appliedPlans);
    }

    public function test_drop_refused_when_referenced_lists_referencing_fks(): void
    {
        FakeDriver::$referencing = [new ReferencingForeignKey('fk_lines_order', new TableReference('lines', null, 'shop'), ['id'])];

        $this->schema('POST', 'table/action', ['action' => 'drop', 'confirmName' => 'orders'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'referenced_table')
            ->assertJson(fn ($json) => $json->where('error.message', fn (string $message): bool => str_contains($message, 'lines.fk_lines_order'))->etc());

        $this->schema('POST', 'table/action', ['action' => 'truncate'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'referenced_table');
        $this->assertSame([], FakeDriver::$appliedPlans);

        $this->schema('POST', 'table/action', ['action' => 'truncate', 'cascade' => true])->assertOk()
            ->assertJsonPath('data.applied', ['TRUNCATE orders CASCADE']);
    }

    public function test_rename_refuses_an_existing_name(): void
    {
        FakeDriver::$definitions['lines'] = $this->table('lines', [$this->column('id', 'int', nullable: false)], ['id'], database: 'shop');

        $this->schema('POST', 'table/action', ['action' => 'rename', 'newName' => 'lines'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_definition');
        $this->schema('POST', 'table/action', ['action' => 'rename'])->assertStatus(422);

        $this->schema('POST', 'table/action', ['action' => 'rename', 'newName' => 'orders_old'])->assertOk()
            ->assertJsonPath('data.applied', ['RENAME orders TO orders_old']);
    }

    public function test_audit_entry_written_without_credentials(): void
    {
        $log = [];
        Log::shouldReceive('channel')->andReturnSelf();
        Log::shouldReceive('info')->andReturnUsing(function (string $action, array $context) use (&$log): void {
            $log[] = [$action, $context];
        });

        $this->schema('POST', 'table/apply', $this->edited() + ['planHash' => $this->planHash()])->assertOk();
        $this->schema('POST', 'table/action', ['action' => 'truncate', 'dryRun' => true])->assertOk();
        $this->schema('POST', 'table/action', ['action' => 'truncate'])->assertOk();

        $entries = array_values(array_filter($log, static fn (array $entry): bool => $entry[0] === 'schema.change'));
        $this->assertCount(2, $entries, 'Dry runs and previews are not audited.');
        $context = $entries[0][1];
        $this->assertSame($this->profile->id, $context['connection_id']);
        $this->assertSame(['shop', null, 'orders', 'alter', 'succeeded', 1, 'ALTER orders', null], [
            $context['database'], $context['schema'], $context['table'], $context['action'], $context['status'],
            $context['statements'], $context['sql'], $context['failed_index'],
        ]);
        $this->assertArrayHasKey('duration_ms', $context);
        $this->assertSame('truncate', $entries[1][1]['action']);
        $this->assertStringNotContainsString('S3cretDbPassw0rd', (string) json_encode($log));
    }

    public function test_metadata_cache_is_flushed_after_apply(): void
    {
        $cache = new MetadataCache($this->app->make(CacheRepository::class), $this->app->make(DatabaseConnectionRegistry::class), 300);
        $this->app->instance(MetadataCache::class, $cache);
        $reads = 0;
        $read = function () use ($cache, &$reads): void {
            $cache->remember($this->user->id, $this->profile, ['probe'], false, function () use (&$reads): array {
                $reads++;

                return [];
            });
        };

        $read();
        $read();
        $this->assertSame(1, $reads);

        $hash = $this->planHash();
        FakeDriver::$applyResult = new SchemaApplyResult(false, [], 0, 'query_failed', 'nope', 1.0);
        $this->schema('POST', 'table/apply', $this->edited() + ['planHash' => $hash])->assertStatus(422);
        $read();
        $this->assertSame(1, $reads, 'Nothing ran: the cache is kept.');

        FakeDriver::$applyResult = null;
        $this->schema('POST', 'table/apply', $this->edited() + ['planHash' => $hash])->assertOk();
        $read();
        $this->assertSame(2, $reads, 'The applied change flushed the cache.');
    }

    public function test_validation_rejects_control_characters_and_oversized_lists(): void
    {
        $bad = $this->edited();
        $bad['definition']['columns'][1]['name'] = "no\x07te";
        $this->schema('POST', 'table/preview', $bad)->assertStatus(422)->assertJsonValidationErrors('definition.columns.1.name');

        $this->schema('POST', 'table/preview', ['table' => "or\nders"] + $this->edited())->assertStatus(422)->assertJsonValidationErrors('table');

        config(['database-connections.schema.max_columns' => 2]);
        $this->schema('POST', 'table/preview', $this->edited())->assertStatus(422)->assertJsonValidationErrors('definition.columns');

        $this->schema('POST', 'table/apply', $this->edited() + ['planHash' => 'not-a-hash'])->assertStatus(422)->assertJsonValidationErrors('planHash');
        $this->schema('POST', 'table/action', ['action' => 'explode'])->assertStatus(422)->assertJsonValidationErrors('action');
        $this->assertSame([], FakeDriver::$appliedPlans);
    }
}
