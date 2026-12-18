<?php

declare(strict_types=1);

namespace Tests\Feature\Query;

use App\Contracts\Network\HostResolverInterface;
use App\Data\Database\ConnectionLimits;
use App\Data\Database\Editor\EditorLimits;
use App\Data\Database\Editor\ScriptRequest;
use App\Data\Database\Query\QueryResult;
use App\Data\Database\Query\ResultColumn;
use App\Enums\DatabaseType;
use App\Enums\Permission;
use App\Enums\Role;
use App\Exceptions\Database\QueryExecutionException;
use App\Models\ConnectionProfile;
use App\Models\QueryHistoryEntry;
use App\Models\SavedQuery;
use App\Models\User;
use App\Services\Database\ConnectionPolicy;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Database\DatabaseConnectionRegistry;
use App\Services\Database\DriverRegistry;
use App\Services\Database\QueryExecutionService;
use App\Services\Database\QueryRunRegistry;
use App\Support\Database\ErrorMessageSanitizer;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Tests\Fixtures\Drivers\FakeDriver;
use Tests\Fixtures\Drivers\FakeMySqlDriver;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\TestCase;

/**
 * The SQL editor API (/api/connections/{id}/query, /api/query-history, /api/saved-queries)
 * against a scripted fake driver. Real engines: tests/Integration/Query.
 */
class QueryApiTest extends TestCase
{
    use RefreshDatabase;

    private const RUN_ID = '6f1c2b8e-1d2a-4c3b-9a8d-0e1f2a3b4c5d';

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
            new ConnectionLimits(connectTimeoutMax: 20, queryTimeoutMax: 120, defaultMaxRows: 500, hardMaxRows: 2000, pingAfterIdleSeconds: 30),
            'test-key',
        ));

        $this->user = User::factory()->role(Role::Developer)->create();
        $this->profile = ConnectionProfile::factory()->for($this->user)->create();
    }

    private function markConnected(?User $user = null): void
    {
        $this->app->make(DatabaseConnectionRegistry::class)->markConnected(($user ?? $this->user)->id, $this->profile, '10.1.21-MariaDB', false);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return TestResponse<JsonResponse>
     */
    private function runSql(string $sql, array $payload = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->user)->postJson(
            sprintf('/api/connections/%d/query', $this->profile->id),
            ['runId' => self::RUN_ID, 'sql' => $sql] + $payload,
        );
    }

    /**
     * @return list<string>
     */
    private static function executedSql(): array
    {
        return array_map(static fn (array $call): string => $call['sql'], FakeDriver::$executed);
    }

    private static function rows(int $count): QueryResult
    {
        return new QueryResult(
            [new ResultColumn('id', 'INT'), new ResultColumn('id', 'INT')],
            array_map(static fn (int $i): array => [$i, null], range(1, $count)),
            1.5,
        );
    }

    public function test_guests_other_users_and_users_without_sql_permission_are_rejected(): void
    {
        $this->postJson(sprintf('/api/connections/%d/query', $this->profile->id), ['runId' => self::RUN_ID, 'sql' => 'SELECT 1'])
            ->assertUnauthorized();

        $other = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->runSql('SELECT 1', as: $other)->assertNotFound();

        $readOnly = User::factory()->role(Role::ReadOnly)->create();
        $this->profile->forceFill(['user_id' => $readOnly->id])->save();
        $this->markConnected($readOnly);
        $this->runSql('SELECT 1', as: $readOnly)->assertForbidden()->assertJsonPath('error.code', 'forbidden');
        $this->assertSame([], FakeDriver::$executed);
    }

    public function test_the_connection_must_be_connected(): void
    {
        $this->runSql('SELECT 1')->assertStatus(409)->assertJsonPath('error.code', 'not_connected');
    }

    public function test_runs_every_statement_in_order_on_one_connection(): void
    {
        $this->markConnected();
        FakeDriver::$queryResults['SELECT a.id, b.id FROM a, b'] = self::rows(2);
        FakeDriver::$queryResults['UPDATE t SET x = 1'] = QueryResult::affected(3, 0.5);

        $response = $this->runSql("SELECT a.id, b.id FROM a, b;\nUPDATE t SET x = 1;\n-- done")->assertOk();

        $this->assertSame(['SELECT a.id, b.id FROM a, b', 'UPDATE t SET x = 1'], self::executedSql());
        $this->assertSame(['connect:shop'], array_values(array_filter(FakeDriver::$log, static fn (string $entry): bool => str_starts_with($entry, 'connect'))));
        $response
            ->assertJsonPath('data.runId', self::RUN_ID)
            ->assertJsonPath('data.statementCount', 2)
            ->assertJsonPath('data.notRun', 0)
            ->assertJsonPath('data.readOnly', false)
            ->assertJsonPath('data.statements.0.status', 'succeeded')
            ->assertJsonPath('data.statements.0.hasResultSet', true)
            ->assertJsonPath('data.statements.0.columns.1.name', 'id')
            ->assertJsonPath('data.statements.0.rows', [[1, null], [2, null]])
            ->assertJsonPath('data.statements.0.range', ['startLine' => 1, 'startColumn' => 1, 'endLine' => 1, 'endColumn' => 28])
            ->assertJsonPath('data.statements.1.affectedRows', 3)
            ->assertJsonPath('data.statements.1.range.startLine', 2);

        $entry = QueryHistoryEntry::query()->sole();
        $this->assertSame($this->user->id, $entry->user_id);
        $this->assertSame('success', $entry->status);
        $this->assertSame(2, $entry->statement_count);
        $this->assertSame(3, $entry->affected_rows);
        $this->assertSame('shop', $entry->database);
    }

    public function test_the_row_limit_is_clamped_to_the_server_maximum(): void
    {
        $this->markConnected();

        $this->runSql('SELECT 1', ['maxRows' => 1500])->assertOk();
        $this->assertSame(1500, FakeDriver::$executed[0]['options']?->maxRows);

        $this->runSql('SELECT 1', ['maxRows' => 999999])->assertUnprocessable()->assertJsonValidationErrors('maxRows');
    }

    public function test_an_error_stops_the_run_unless_asked_to_continue(): void
    {
        $this->markConnected();
        FakeDriver::$queryResults['SELECT bad'] = new QueryExecutionException('Unknown column "bad"', '42S22', '1054');

        $this->runSql('SELECT 1; SELECT bad; SELECT 3')->assertOk()
            ->assertJsonPath('data.statements.1.status', 'failed')
            ->assertJsonPath('data.statements.1.error', ['code' => 'query_failed', 'message' => 'Unknown column "bad"', 'sqlState' => '42S22', 'engineCode' => '1054'])
            ->assertJsonCount(2, 'data.statements')
            ->assertJsonPath('data.notRun', 1);
        $this->assertSame(['SELECT 1', 'SELECT bad'], self::executedSql());
        $this->assertSame('error', QueryHistoryEntry::query()->sole()->status);

        FakeDriver::$executed = [];
        $this->runSql('SELECT 1; SELECT bad; SELECT 3', ['stopOnError' => false])->assertOk()
            ->assertJsonCount(3, 'data.statements')
            ->assertJsonPath('data.notRun', 0);
        $this->assertSame(['SELECT 1', 'SELECT bad', 'SELECT 3'], self::executedSql());
    }

    public function test_runs_only_the_statement_at_the_cursor(): void
    {
        $this->markConnected();

        $this->runSql("SELECT 1;\nSELECT 2;\nSELECT 3;", ['cursor' => ['line' => 2, 'column' => 3]])->assertOk()
            ->assertJsonPath('data.statementCount', 1)
            ->assertJsonPath('data.statements.0.range.startLine', 2);

        $this->assertSame(['SELECT 2'], self::executedSql());
        $this->assertSame('SELECT 2', QueryHistoryEntry::query()->sole()->sql, 'History keeps what ran.');
    }

    public function test_positions_match_the_editor_text_including_leading_blank_lines(): void
    {
        $this->markConnected();

        // TrimStrings must not touch the SQL: ranges and the cursor are editor positions.
        $this->runSql("\n\n  SELECT 1;\n  SELECT 2;\n", ['cursor' => ['line' => 4, 'column' => 3]])->assertOk()
            ->assertJsonPath('data.statements.0.sql', 'SELECT 2')
            ->assertJsonPath('data.statements.0.range.startLine', 4)
            ->assertJsonPath('data.statements.0.range.startColumn', 3);

        $this->runSql("\n\n  SELECT 1;", ['runId' => 'b6a2f1de-1f4a-4c8e-9d0a-3e5f7c9b1a20'])->assertOk()
            ->assertJsonPath('data.statements.0.range.startLine', 3);
    }

    public function test_history_does_not_keep_passwords(): void
    {
        $this->markConnected();

        $this->runSql("CREATE USER 'app'@'%' IDENTIFIED BY 'TopSecret1';")->assertOk();

        $this->assertSame(["CREATE USER 'app'@'%' IDENTIFIED BY 'TopSecret1'"], self::executedSql(), 'The server runs the SQL as typed.');
        $this->assertStringNotContainsString('TopSecret1', QueryHistoryEntry::query()->sole()->sql);
    }

    public function test_saved_scripts_keep_their_text_exactly(): void
    {
        $sql = "\n-- header\nSELECT 1;\n\n";

        $id = $this->actingAs($this->user)->postJson('/api/saved-queries', ['name' => 'Exact', 'sql' => $sql])
            ->assertCreated()->json('data.id');

        $this->assertSame($sql, SavedQuery::query()->whereKey($id)->sole()->sql);
    }

    public function test_a_transaction_left_open_is_rolled_back_at_the_end(): void
    {
        $this->markConnected();

        $this->runSql("BEGIN;\nUPDATE t SET x = 1;")->assertOk()->assertJsonPath('data.transactionRolledBack', true);
        $this->assertContains('rollback', FakeDriver::$log);

        FakeDriver::$log = [];
        $this->runSql('BEGIN; UPDATE t SET x = 1; COMMIT;')->assertOk()->assertJsonPath('data.transactionRolledBack', false);
        $this->assertNotContains('rollback', FakeDriver::$log);
    }

    public function test_rows_are_capped_across_the_run(): void
    {
        $this->app->instance(EditorLimits::class, new EditorLimits(maxResultSets: 2, maxTotalRows: 5));
        $this->markConnected();
        FakeDriver::$queryResults['SELECT a'] = self::rows(3);
        FakeDriver::$queryResults['SELECT b'] = self::rows(2);
        FakeDriver::$queryResults['SELECT c'] = self::rows(1);

        $this->runSql('SELECT a; SELECT b; SELECT c')->assertOk()
            ->assertJsonPath('data.statements.0.rowCount', 3)
            ->assertJsonPath('data.statements.1.rowCount', 2)
            ->assertJsonPath('data.statements.2.rowsOmitted', true)
            ->assertJsonPath('data.statements.2.rows', [])
            ->assertJsonPath('data.statements.2.columns.0.name', 'id');

        // Each statement fetches at most what is left of the 5-row budget.
        $this->assertSame([5, 2, 1], array_map(static fn (array $call): ?int => $call['options']?->maxRows, FakeDriver::$executed));
    }

    public function test_every_result_set_of_a_batch_is_returned_within_the_run_budget(): void
    {
        $this->app->instance(EditorLimits::class, new EditorLimits(maxResultSets: 3, maxTotalRows: 6));
        $this->markConnected();
        $first = self::rows(2);
        FakeDriver::$queryResults['EXEC report'] = new QueryResult($first->columns, $first->rows, 2.0, 4, messages: ['done'], moreResults: [self::rows(3), self::rows(3), self::rows(1)]);

        $this->runSql('EXEC report')->assertOk()
            ->assertJsonPath('data.statements.0.rowCount', 2)
            ->assertJsonPath('data.statements.0.affectedRows', 4)
            ->assertJsonPath('data.statements.0.messages', ['done'])
            ->assertJsonCount(3, 'data.statements.0.moreResults')
            ->assertJsonPath('data.statements.0.moreResults.0.rowCount', 3)
            ->assertJsonPath('data.statements.0.moreResults.0.rowsOmitted', false)
            ->assertJsonPath('data.statements.0.moreResults.0.columns.0.name', 'id')
            // 2 + 3 rows leave one of the six: the next set is cut to it.
            ->assertJsonPath('data.statements.0.moreResults.1.rowCount', 1)
            ->assertJsonPath('data.statements.0.moreResults.1.truncated', true)
            // Three result sets were sent: the fourth is not.
            ->assertJsonPath('data.statements.0.moreResults.2.rowsOmitted', true)
            ->assertJsonPath('data.statements.0.moreResults.2.rows', []);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidRuns(): array
    {
        return [
            'missing run id' => [['runId' => null], 'runId'],
            'run id is not a uuid' => [['runId' => 'abc'], 'runId'],
            'empty sql' => [['sql' => ''], 'sql'],
            'cursor without column' => [['cursor' => ['line' => 1]], 'cursor.column'],
            'control characters in database' => [['database' => "sh\x00op"], 'database'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('invalidRuns')]
    public function test_validation(array $payload, string $field): void
    {
        $this->markConnected();

        $this->actingAs($this->user)
            ->postJson(sprintf('/api/connections/%d/query', $this->profile->id), $payload + ['runId' => self::RUN_ID, 'sql' => 'SELECT 1'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);
    }

    public function test_scripts_without_statements_or_with_too_many_are_rejected(): void
    {
        $this->app->instance(EditorLimits::class, new EditorLimits(maxStatements: 2));
        $this->markConnected();

        $this->runSql("-- nothing\n;;")->assertUnprocessable()->assertJsonPath('error.code', 'empty_script');
        $this->runSql('SELECT 1; SELECT 2; SELECT 3')->assertUnprocessable()->assertJsonPath('error.code', 'too_many_statements');
        $this->assertSame([], FakeDriver::$executed);
        $this->assertSame(0, QueryHistoryEntry::query()->count());
    }

    public function test_the_database_must_exist_on_the_server(): void
    {
        $this->markConnected();
        FakeDriver::$databases = ['shop', 'reports'];

        $this->runSql('SELECT 1', ['database' => 'reports'])->assertOk()->assertJsonPath('data.database', 'reports');
        $this->assertContains('connect:reports', FakeDriver::$log, 'A connection opened on the chosen database.');

        $this->runSql('SELECT 1', ['database' => 'nope'])->assertUnprocessable()->assertJsonPath('error.code', 'unknown_database');
    }

    public function test_users_who_may_not_modify_data_run_in_read_only_mode(): void
    {
        $this->markConnected();
        $user = new class extends User
        {
            public function hasPermission(Permission $permission): bool
            {
                return $permission === Permission::ExecuteSql || $permission === Permission::ViewStructure;
            }
        };
        $user->forceFill($this->user->getAttributes());
        $user->exists = true;

        $run = $this->app->make(QueryExecutionService::class)->run($user, $this->profile, new ScriptRequest(self::RUN_ID, 'UPDATE t SET x = 1'));

        $this->assertTrue($run->readOnly);
        $this->assertTrue(FakeDriver::$executed[0]['options']?->readOnly);
    }

    public function test_a_run_in_progress_can_be_cancelled_by_its_owner_only(): void
    {
        $this->markConnected();
        $runs = $this->app->make(QueryRunRegistry::class);
        $runs->start($this->user->id, self::RUN_ID, $this->profile->id, 'shop', '4242');
        $url = sprintf('/api/connections/%d/query/%s/cancel', $this->profile->id, self::RUN_ID);

        $other = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->actingAs($other)->postJson($url)->assertNotFound();

        $this->actingAs($this->user)->postJson($url)->assertStatus(202)->assertJsonPath('data.interrupted', true);
        $this->assertSame(['4242'], FakeDriver::$cancelled);
        $this->assertTrue($runs->isCancelled($this->user->id, self::RUN_ID));

        $runs->finish($this->user->id, self::RUN_ID);
        $this->postJson($url)->assertNotFound()->assertJsonPath('error.code', 'run_not_found');
        $this->postJson(sprintf('/api/connections/%d/query/not-a-uuid/cancel', $this->profile->id))->assertNotFound();
    }

    public function test_a_run_id_cannot_be_reused_while_running(): void
    {
        $this->markConnected();
        $this->app->make(QueryRunRegistry::class)->start($this->user->id, self::RUN_ID, $this->profile->id, null, null);

        $this->runSql('SELECT 1')->assertStatus(409)->assertJsonPath('error.code', 'run_in_progress');
    }

    public function test_history_is_private_searchable_and_pruned(): void
    {
        $this->app->instance(EditorLimits::class, new EditorLimits(historyLimit: 3));
        $this->markConnected();

        foreach (['SELECT 1', 'SELECT 2', 'SELECT customers', 'SELECT 4'] as $sql) {
            $this->runSql($sql)->assertOk();
        }

        $this->assertSame(3, QueryHistoryEntry::query()->count(), 'Only the newest 3 are kept.');

        $list = $this->getJson('/api/query-history')->assertOk()->assertJsonPath('meta.total', 3);
        $this->assertSame(['SELECT 4', 'SELECT customers', 'SELECT 2'], array_column((array) $list->json('data'), 'preview'));
        $this->assertArrayNotHasKey('sql', (array) $list->json('data.0'));

        $this->getJson('/api/query-history?search=custom')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/query-history?search=%25')->assertOk()->assertJsonCount(0, 'data');

        $id = (int) $list->json('data.0.id');
        $this->getJson("/api/query-history/{$id}")->assertOk()->assertJsonPath('data.sql', 'SELECT 4');

        $other = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->actingAs($other)->getJson("/api/query-history/{$id}")->assertNotFound();
        $this->actingAs($other)->deleteJson("/api/query-history/{$id}")->assertNotFound();
        $this->actingAs($other)->getJson('/api/query-history')->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($this->user)->deleteJson("/api/query-history/{$id}")->assertNoContent();
        $this->deleteJson('/api/query-history')->assertNoContent();
        $this->assertSame(0, QueryHistoryEntry::query()->count());
    }

    public function test_saved_queries_crud_and_ownership(): void
    {
        $this->actingAs($this->user);

        $id = (int) $this->postJson('/api/saved-queries', [
            'name' => '  Monthly report ',
            'sql' => 'SELECT * FROM orders',
            'connectionId' => $this->profile->id,
            'database' => 'shop',
        ])->assertCreated()->assertJsonPath('data.name', 'Monthly report')->json('data.id');

        $this->getJson('/api/saved-queries')->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonMissingPath('data.0.sql');
        $this->getJson("/api/saved-queries/{$id}")->assertOk()->assertJsonPath('data.sql', 'SELECT * FROM orders');
        $this->putJson("/api/saved-queries/{$id}", ['name' => 'Renamed', 'sql' => 'SELECT 2'])->assertOk()
            ->assertJsonPath('data.connectionId', null)
            ->assertJsonPath('data.sql', 'SELECT 2');

        $other = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->actingAs($other)->getJson("/api/saved-queries/{$id}")->assertNotFound();
        $this->actingAs($other)->putJson("/api/saved-queries/{$id}", ['name' => 'x', 'sql' => 'y'])->assertNotFound();
        $this->actingAs($other)->postJson('/api/saved-queries', ['name' => 'x', 'sql' => 'y', 'connectionId' => $this->profile->id])
            ->assertUnprocessable()->assertJsonValidationErrors('connectionId');

        $this->actingAs($this->user)->deleteJson("/api/saved-queries/{$id}")->assertNoContent();
        $this->assertSame(0, SavedQuery::query()->count());

        $readOnly = User::factory()->role(Role::ReadOnly)->create();
        $this->actingAs($readOnly)->getJson('/api/saved-queries')->assertForbidden();
    }

    public function test_saved_queries_are_limited_per_user(): void
    {
        $this->app->instance(EditorLimits::class, new EditorLimits(savedQueriesLimit: 1));
        $this->actingAs($this->user);

        $this->postJson('/api/saved-queries', ['name' => 'one', 'sql' => 'SELECT 1'])->assertCreated();
        $this->postJson('/api/saved-queries', ['name' => 'two', 'sql' => 'SELECT 2'])->assertUnprocessable()->assertJsonValidationErrors('name');
    }
}
