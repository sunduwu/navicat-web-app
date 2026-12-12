<?php

declare(strict_types=1);

namespace Tests\Feature\Objects;

use App\Contracts\Network\HostResolverInterface;
use App\Data\Database\ConnectionLimits;
use App\Data\Database\Objects\ObjectApplyResult;
use App\Data\Database\Objects\RoutineParameter;
use App\Data\Database\Objects\RoutineRunResult;
use App\Data\Database\Query\QueryResult;
use App\Data\Database\Query\ResultColumn;
use App\Enums\DatabaseType;
use App\Enums\Role;
use App\Exceptions\Database\NotConnectedException;
use App\Models\ConnectionProfile;
use App\Models\QueryHistoryEntry;
use App\Models\User;
use App\Services\Database\ConnectionPolicy;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Database\DatabaseConnectionRegistry;
use App\Services\Database\DriverRegistry;
use App\Support\Database\ErrorMessageSanitizer;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Psr\Log\NullLogger;
use Tests\Fixtures\Drivers\FakeDriver;
use Tests\Fixtures\Drivers\FakeMySqlDriver;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\TestCase;

/**
 * The object editor API (/api/connections/{id}/schema/object/*) against the fake
 * driver: permissions, stale definitions, preview/apply agreement, drops, audit and
 * history. Real engines: tests/Integration/Objects and tests/Integration/Drivers.
 */
class ObjectApiTest extends TestCase
{
    use RefreshDatabase;

    private const VIEW = 'CREATE VIEW v AS SELECT 1';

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
        FakeDriver::$objects = ['view:v' => self::VIEW];
    }

    /**
     * @return array{User, ConnectionProfile}
     */
    private function owner(Role $role): array
    {
        $user = User::factory()->role($role)->create();
        $profile = ConnectionProfile::factory()->for($user)->withPassword('S3cretDbPassw0rd')->create();
        $this->app->make(DatabaseConnectionRegistry::class)->markConnected($user->id, $profile, '10.1.21-MariaDB', false);

        return [$user, $profile];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return TestResponse<JsonResponse>
     */
    private function object(string $method, string $endpoint, array $payload = [], ?User $as = null, ?ConnectionProfile $profile = null): TestResponse
    {
        $url = sprintf('/api/connections/%d/schema/object%s', ($profile ?? $this->profile)->id, $endpoint === '' ? '' : '/'.$endpoint);
        $payload += ['database' => 'shop', 'kind' => 'view', 'name' => 'v'];

        return $method === 'GET'
            ? $this->actingAs($as ?? $this->user)->getJson($url.'?'.http_build_query($payload))
            : $this->actingAs($as ?? $this->user)->postJson($url, $payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function edit(string $statement = 'CREATE VIEW v AS SELECT 2'): array
    {
        return ['statement' => $statement, 'baseVersion' => hash('sha256', self::VIEW)];
    }

    public function test_read_definition_and_info(): void
    {
        $this->object('GET', '')
            ->assertOk()
            ->assertJsonPath('data.definition', self::VIEW)
            ->assertJsonPath('data.version', hash('sha256', self::VIEW))
            ->assertJsonPath('data.info.rename', ['view'])
            ->assertJsonPath('data.parameters', null);

        $this->object('GET', '', ['name' => ''])->assertOk()->assertJsonPath('data.definition', null)->assertJsonPath('data.info.definerClause', false);
        $this->object('GET', '', ['name' => 'missing'])->assertNotFound()->assertJsonPath('error.code', 'object_not_found');
    }

    public function test_read_only_users_get_definitions_but_cannot_save(): void
    {
        [$reader, $profile] = $this->owner(Role::ReadOnly);

        $this->object('GET', '', [], $reader, $profile)->assertOk()->assertJsonPath('data.definition', self::VIEW);
        $this->object('POST', 'preview', $this->edit(), $reader, $profile)->assertForbidden();
        $this->object('POST', 'apply', $this->edit() + ['planHash' => str_repeat('a', 64)], $reader, $profile)->assertForbidden();
        $this->object('POST', 'action', ['action' => 'drop', 'dryRun' => true], $reader, $profile)->assertForbidden();
        $this->object('POST', 'maintenance', ['table' => 't', 'action' => 'analyze', 'dryRun' => true], $reader, $profile)->assertForbidden();
    }

    public function test_preview_and_apply_with_plan_hash(): void
    {
        $preview = $this->object('POST', 'preview', $this->edit())->assertOk();
        $preview->assertJsonPath('data.statements', ['DROP v', 'CREATE VIEW v AS SELECT 2'])->assertJsonPath('data.path', 'drop_create');

        $this->object('POST', 'apply', $this->edit() + ['planHash' => $preview->json('data.planHash')])
            ->assertOk()
            ->assertJsonPath('data.result.status', 'succeeded')
            ->assertJsonPath('data.object.name', 'v')
            ->assertJsonPath('data.definition', 'CREATE VIEW v AS SELECT 2')
            ->assertJsonPath('data.version', hash('sha256', 'CREATE VIEW v AS SELECT 2'));
    }

    public function test_failed_apply_reports_the_outcome(): void
    {
        FakeDriver::$objectApplyResult = new ObjectApplyResult(false, [], 2, 'query_failed', 'Unknown column', true);
        $hash = $this->object('POST', 'preview', $this->edit())->json('data.planHash');

        $this->object('POST', 'apply', $this->edit() + ['planHash' => $hash])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'query_failed')
            ->assertJsonPath('error.details.restored', true)
            ->assertJsonPath('error.details.failedIndex', 2);
    }

    public function test_stale_version_is_409(): void
    {
        $this->object('POST', 'preview', ['statement' => 'CREATE VIEW v AS SELECT 2', 'baseVersion' => str_repeat('0', 64)])
            ->assertStatus(409)->assertJsonPath('error.code', 'schema_stale');
        $this->object('POST', 'preview', ['statement' => 'CREATE VIEW v AS SELECT 2'])
            ->assertStatus(409)->assertJsonPath('error.code', 'schema_stale');
    }

    public function test_preview_mismatch_is_409(): void
    {
        $this->object('POST', 'apply', $this->edit() + ['planHash' => str_repeat('a', 64)])
            ->assertStatus(409)->assertJsonPath('error.code', 'preview_mismatch');
        $this->assertSame([], array_values(array_filter(FakeDriver::$objectCalls, static fn (array $call): bool => $call[0] === 'apply')));
    }

    public function test_new_object_name_taken_is_refused(): void
    {
        $this->object('POST', 'preview', ['name' => '', 'statement' => 'CREATE VIEW v AS SELECT 3'])
            ->assertStatus(422)->assertJsonPath('error.code', 'object_exists');
        $this->object('POST', 'preview', ['name' => '', 'statement' => 'CREATE VIEW w AS SELECT 3'])
            ->assertOk()->assertJsonPath('data.path', 'create');
        $this->object('POST', 'preview', $this->edit('CREATE VIEW v2 AS SELECT 3') + ['baseVersion' => hash('sha256', self::VIEW)])
            ->assertOk()->assertJsonPath('data.path', 'copy');
    }

    public function test_invalid_statement_is_refused_before_the_driver_is_called(): void
    {
        foreach (['CREATE VIEW v AS SELECT 1; DROP TABLE t', 'DROP TABLE t', 'CREATE TABLE v (a int)'] as $statement) {
            $this->object('POST', 'preview', $this->edit($statement))->assertStatus(422)->assertJsonPath('error.code', 'invalid_statement');
        }

        $this->object('POST', 'preview', $this->edit('CREATE FUNCTION v() RETURNS INT RETURN 1'))
            ->assertStatus(422)->assertJsonPath('error.code', 'wrong_object');

        config()->set('database-connections.schema.max_statement_bytes', 10);
        $this->object('POST', 'preview', $this->edit())->assertStatus(422)->assertJsonPath('error.code', 'invalid_statement');

        $this->assertSame([], array_values(array_filter(FakeDriver::$objectCalls, static fn (array $call): bool => $call[0] === 'plan')));
    }

    public function test_materialized_view_and_run_need_sql_execute(): void
    {
        [$developer, $profile] = $this->owner(Role::Developer);
        $this->object('POST', 'preview', ['kind' => 'materialized_view', 'name' => '', 'statement' => 'CREATE MATERIALIZED VIEW mv AS SELECT 1'], $developer, $profile)->assertForbidden();

        Gate::define('sql.execute', static fn (): bool => false);
        $this->object('POST', 'preview', ['kind' => 'materialized_view', 'name' => '', 'statement' => 'CREATE MATERIALIZED VIEW mv AS SELECT 1'])->assertForbidden();
        $this->object('POST', 'action', ['kind' => 'materialized_view', 'name' => 'mv', 'action' => 'refresh', 'dryRun' => true])->assertForbidden();
        $this->object('POST', 'run', ['kind' => 'procedure', 'name' => 'p', 'arguments' => []])->assertForbidden();
        $this->object('POST', 'preview', $this->edit())->assertOk();
    }

    public function test_drop_needs_confirm_name_but_dry_run_does_not(): void
    {
        $this->object('POST', 'action', ['action' => 'drop', 'dryRun' => true])
            ->assertOk()->assertJsonPath('data.statements', ['DROP v'])->assertJsonPath('data.destructive', true);
        $this->object('POST', 'action', ['action' => 'drop'])->assertStatus(422);
        $this->object('POST', 'action', ['action' => 'drop', 'confirmName' => 'V'])->assertStatus(422);
        $this->object('POST', 'action', ['action' => 'drop', 'confirmName' => 'v'])->assertOk()->assertJsonPath('data.applied', ['DROP v']);
    }

    public function test_rename_refuses_an_existing_name(): void
    {
        FakeDriver::$objects['view:w'] = 'CREATE VIEW w AS SELECT 1';

        $this->object('POST', 'action', ['action' => 'rename', 'newName' => 'w'])->assertStatus(422)->assertJsonPath('error.code', 'object_exists');
        $this->object('POST', 'action', ['action' => 'rename', 'newName' => 'x'])->assertOk()->assertJsonPath('data.object.name', 'x');
    }

    public function test_maintenance_returns_messages(): void
    {
        $this->object('POST', 'maintenance', ['table' => 'orders', 'action' => 'analyze', 'dryRun' => true])
            ->assertOk()->assertJsonPath('data.statements', ['ANALYZE orders']);
        $this->object('POST', 'maintenance', ['table' => 'orders', 'action' => 'analyze'])
            ->assertOk()->assertJsonPath('data.messages', ['done']);
    }

    public function test_audit_has_no_statement_text_or_arguments(): void
    {
        $log = [];
        Log::shouldReceive('channel')->andReturnSelf();
        Log::shouldReceive('info')->andReturnUsing(function (string $action, array $context) use (&$log): void {
            $log[] = [$action, $context];
        });

        $hash = $this->object('POST', 'preview', $this->edit('CREATE VIEW v AS SELECT \'s3cret-literal\''))->json('data.planHash');
        $this->object('POST', 'apply', $this->edit('CREATE VIEW v AS SELECT \'s3cret-literal\'') + ['planHash' => $hash])->assertOk();
        FakeDriver::$parameters = [new RoutineParameter(1, 'a', 'IN', 'varchar(20)')];
        $this->object('POST', 'run', ['kind' => 'procedure', 'name' => 'p', 'arguments' => ['s3cret-argument']])->assertOk();

        $entries = array_values(array_filter($log, static fn (array $entry): bool => in_array($entry[0], ['object.save', 'object.run'], true)));
        $this->assertCount(2, $entries, 'Previews are not audited.');
        $this->assertSame(['view', 'v', 'succeeded'], [$entries[0][1]['kind'], $entries[0][1]['name'], $entries[0][1]['status']]);
        $text = json_encode($entries, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('s3cret', $text);
        $this->assertStringContainsString(hash('sha256', 'CREATE VIEW v AS SELECT \'s3cret-literal\''), $text);
    }

    public function test_run_records_history_with_placeholders(): void
    {
        FakeDriver::$parameters = [new RoutineParameter(1, 'a', 'IN', 'int'), new RoutineParameter(2, 'b', 'OUT', 'int')];
        FakeDriver::$runResult = new RoutineRunResult(
            [new QueryResult([new ResultColumn('x')], [[1]], 1.0)],
            ['b' => '7'],
            2.0,
            'CALL `shop`.`p`(?, @dbs_p2)',
        );

        $this->object('POST', 'run', ['kind' => 'procedure', 'name' => 'p', 'arguments' => ['41']])
            ->assertOk()
            ->assertJsonCount(2, 'data.statements')
            ->assertJsonPath('data.statements.0.sql', 'CALL `shop`.`p`(?, @dbs_p2)')
            ->assertJsonPath('data.statements.1.columns.0.name', 'b')
            ->assertJsonPath('data.statements.1.rows.0.0', '7');

        $entry = QueryHistoryEntry::query()->sole();
        $this->assertSame('CALL `shop`.`p`(?, @dbs_p2)', $entry->sql);
        $this->assertStringNotContainsString('41', $entry->sql);
        $this->assertSame([['run', ['41']]], array_values(array_filter(FakeDriver::$objectCalls, static fn (array $call): bool => $call[0] === 'run')));
    }

    public function test_cannot_use_another_users_connection(): void
    {
        [$other] = $this->owner(Role::DatabaseAdministrator);

        $this->object('GET', '', [], $other)->assertNotFound();
        $this->object('POST', 'preview', $this->edit(), $other)->assertNotFound();
        $this->object('POST', 'action', ['action' => 'drop', 'confirmName' => 'v'], $other)->assertNotFound();
        $this->object('POST', 'run', ['kind' => 'procedure', 'name' => 'p', 'arguments' => []], $other)->assertNotFound();
        $this->assertSame([], FakeDriver::$objectCalls);
    }

    public function test_a_save_that_loses_the_connection_is_audited(): void
    {
        $log = [];
        Log::shouldReceive('channel')->andReturnSelf();
        Log::shouldReceive('info')->andReturnUsing(function (string $action, array $context) use (&$log): void {
            $log[] = [$action, $context];
        });
        $hash = $this->object('POST', 'preview', $this->edit())->assertOk()->json('data.planHash');
        FakeDriver::$objectApplyException = new NotConnectedException('The connection to the database server was lost.');

        $this->object('POST', 'apply', $this->edit() + ['planHash' => $hash])->assertStatus(409)->assertJsonPath('error.code', 'not_connected');

        $entries = array_values(array_filter($log, static fn (array $entry): bool => $entry[0] === 'object.save'));
        $this->assertCount(1, $entries);
        $this->assertSame(['v', 'failed'], [$entries[0][1]['name'], $entries[0][1]['status']]);
    }
}
