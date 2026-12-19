<?php

declare(strict_types=1);

namespace Tests\Feature\Data;

use App\Contracts\Network\HostResolverInterface;
use App\Data\Database\ConnectionLimits;
use App\Data\Database\Metadata\ColumnInfo;
use App\Data\Database\Metadata\IndexInfo;
use App\Data\Database\Metadata\TableInfo;
use App\Data\Database\Query\QueryResult;
use App\Data\Database\Query\ResultColumn;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\FilterOperator;
use App\Enums\Role;
use App\Enums\SortDirection;
use App\Exceptions\Database\QueryExecutionException;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Database\ConnectionPolicy;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Database\DatabaseConnectionRegistry;
use App\Services\Database\DriverRegistry;
use App\Support\Database\ErrorMessageSanitizer;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Tests\Fixtures\Drivers\FakeDriver;
use Tests\Fixtures\Drivers\FakeMySqlDriver;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\TestCase;

/**
 * The table data API (/api/connections/{id}/data/*) against a scripted fake driver:
 * authorization, validation, row keys, what may be edited, and the transaction around
 * applied changes. Real engines: tests/Integration/Data and the driver contract tests.
 */
class TableDataApiTest extends TestCase
{
    use RefreshDatabase;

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

        $this->user = User::factory()->role(Role::Developer)->create();
        $this->profile = ConnectionProfile::factory()->for($this->user)->create();

        FakeDriver::$tables = [
            new TableInfo('orders', null, DatabaseObjectType::Table, null, 1200),
            new TableInfo('big_orders', null, DatabaseObjectType::View),
        ];
        FakeDriver::$columns = [
            new ColumnInfo('id', 1, 'int(11)', false, null, autoIncrement: true, primaryKey: true),
            new ColumnInfo('note', 2, 'varchar(50)', true),
            new ColumnInfo('doc', 3, 'blob', true),
            new ColumnInfo('total', 4, 'int(11)', true, generationExpression: 'id * 2'),
        ];
        FakeDriver::$indexes = [new IndexInfo('PRIMARY', ['id'], unique: true, primary: true)];
        FakeDriver::$tableData = new QueryResult(
            [new ResultColumn('id'), new ResultColumn('note'), new ResultColumn('doc'), new ResultColumn('total')],
            [[1, 'a', null, 2], [2, null, null, 4]],
            1.5,
            truncated: true,
        );
    }

    private function markConnected(?User $user = null): void
    {
        $this->app->make(DatabaseConnectionRegistry::class)->markConnected(($user ?? $this->user)->id, $this->profile, '10.1.21-MariaDB', false);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return TestResponse<JsonResponse>
     */
    private function data(string $endpoint, array $payload = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->user)->postJson(
            sprintf('/api/connections/%d/data/%s', $this->profile->id, $endpoint),
            $payload + ['database' => 'shop', 'table' => 'orders'],
        );
    }

    /**
     * @return list<string>
     */
    private static function executedSql(): array
    {
        return array_map(static fn (array $call): string => $call['sql'], FakeDriver::$executed);
    }

    public function test_guests_other_users_and_disconnected_profiles_are_rejected(): void
    {
        $this->postJson(sprintf('/api/connections/%d/data/rows', $this->profile->id), ['database' => 'shop', 'table' => 'orders'])->assertUnauthorized();
        $this->data('rows', [], User::factory()->role(Role::Developer)->create())->assertNotFound();
        $this->data('rows')->assertStatus(409)->assertJsonPath('error.code', 'not_connected');
    }

    public function test_a_page_describes_columns_key_and_what_may_be_edited(): void
    {
        $this->markConnected();

        $this->data('rows', ['page' => 2, 'perPage' => 50])->assertOk()
            ->assertJsonPath('data.table.kind', 'table')
            ->assertJsonPath('data.columns.0.name', 'id')
            ->assertJsonPath('data.columns.0.primaryKey', true)
            ->assertJsonPath('data.columns.2.binary', true)
            ->assertJsonPath('data.columns.3.generated', true)
            ->assertJsonPath('data.rows', [[1, 'a', null, 2], [2, null, null, 4]])
            ->assertJsonPath('data.page', 2)
            ->assertJsonPath('data.perPage', 50)
            ->assertJsonPath('data.hasMore', true)
            ->assertJsonPath('data.rowEstimate', 1200)
            ->assertJsonPath('data.key', ['id'])
            ->assertJsonPath('data.orderBy', [['column' => 'id', 'direction' => 'asc']])
            ->assertJsonPath('data.editing', ['insert' => true, 'update' => true, 'delete' => true, 'reason' => null]);

        $request = FakeDriver::$tableDataRequests[0];
        $this->assertSame(['id', 'note', 'doc', 'total'], $request->columns, 'Every column, in the described order.');
        $this->assertSame(50, $request->perPage);
        $this->assertSame(50, $request->offset());
    }

    public function test_a_hidden_key_column_is_read_and_marked_hidden(): void
    {
        // CockroachDB's rowid on a table without a primary key.
        FakeDriver::$columns = [
            new ColumnInfo('a', 1, 'bigint', true),
            new ColumnInfo('rowid', 2, 'bigint', false, 'unique_rowid()', autoIncrement: true, primaryKey: true, hidden: true),
        ];
        FakeDriver::$indexes = [new IndexInfo('loose_pkey', ['rowid'], unique: true, primary: true)];
        FakeDriver::$tableData = new QueryResult([new ResultColumn('a'), new ResultColumn('rowid')], [[1, '1237232836194271233']], 1.0);
        $this->markConnected();

        $this->data('rows')->assertOk()
            ->assertJsonPath('data.columns.0.hidden', false)
            ->assertJsonPath('data.columns.1.hidden', true)
            ->assertJsonPath('data.key', ['rowid'])
            ->assertJsonPath('data.rows', [[1, '1237232836194271233']]);

        $this->assertSame(['a', 'rowid'], FakeDriver::$tableDataRequests[0]->columns, 'The hidden key is still read.');
    }

    public function test_sort_filter_and_search_reach_the_driver(): void
    {
        $this->markConnected();

        $this->data('rows', [
            'sort' => [['column' => 'note', 'direction' => 'desc']],
            'filter' => ['matchAll' => false, 'conditions' => [
                ['column' => 'note', 'operator' => 'contains', 'value' => ' a '],
                ['column' => 'note', 'operator' => 'is_null'],
            ]],
            'search' => '  x ',
        ])->assertOk()->assertJsonPath('data.orderBy', [['column' => 'note', 'direction' => 'desc']]);

        $request = FakeDriver::$tableDataRequests[0];
        $this->assertSame('note', $request->orderBy[0]->column);
        $this->assertSame(SortDirection::Descending, $request->orderBy[0]->direction);
        $this->assertFalse($request->filter?->matchAll);
        $this->assertSame(FilterOperator::Contains, $request->filter->conditions[0]->operator);
        $this->assertSame(' a ', $request->filter->conditions[0]->value, 'Filter values are kept as typed.');
        $this->assertNull($request->filter->conditions[1]->value);
        $this->assertSame('  x ', $request->search);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidRows(): array
    {
        return [
            'no table' => [['table' => ''], 'table'],
            'control characters' => [['table' => "or\x00ders"], 'table'],
            'page size' => [['perPage' => 50000], 'perPage'],
            'direction' => [['sort' => [['column' => 'id', 'direction' => 'sideways']]], 'sort.0.direction'],
            'operator' => [['filter' => ['conditions' => [['column' => 'id', 'operator' => 'regexp', 'value' => 'x']]]], 'filter.conditions.0.operator'],
            'missing value' => [['filter' => ['conditions' => [['column' => 'id', 'operator' => 'eq']]]], 'filter.conditions.0.value'],
            'too many conditions' => [['filter' => ['conditions' => array_fill(0, 21, ['column' => 'id', 'operator' => 'is_null'])]], 'filter.conditions'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('invalidRows')]
    public function test_row_requests_are_validated(array $payload, string $field): void
    {
        $this->markConnected();

        $this->data('rows', $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame([], FakeDriver::$tableDataRequests);
    }

    public function test_unknown_tables_are_not_found(): void
    {
        $this->markConnected();

        $this->data('rows', ['table' => 'nope'])->assertNotFound()->assertJsonPath('error.code', 'object_not_found');
    }

    public function test_the_exact_count_is_read_on_request(): void
    {
        $this->markConnected();
        FakeDriver::$tableData = new QueryResult([new ResultColumn('id')], [[1]], 1.0, totalRows: 1234);

        $this->data('count', ['search' => 'x'])->assertOk()->assertJsonPath('data.total', 1234);
        $this->assertTrue(FakeDriver::$tableDataRequests[0]->withTotal);
        $this->assertSame('x', FakeDriver::$tableDataRequests[0]->search);
    }

    public function test_views_and_read_only_users_cannot_edit(): void
    {
        $this->markConnected();

        $this->data('rows', ['table' => 'big_orders'])->assertOk()
            ->assertJsonPath('data.table.kind', 'view')
            ->assertJsonPath('data.key', null)
            ->assertJsonPath('data.editing.update', false);
        $this->data('changes', ['table' => 'big_orders', 'changes' => [['type' => 'insert', 'values' => ['note' => 'x']]]])
            ->assertUnprocessable()->assertJsonPath('error.code', 'editing_not_allowed');

        $reader = User::factory()->role(Role::ReadOnly)->create();
        $this->profile->user_id = $reader->id;
        $this->profile->save();
        $this->markConnected($reader);

        $this->data('rows', [], $reader)->assertOk()->assertJsonPath('data.editing.insert', false)
            ->assertJsonPath('data.editing.reason', 'You need the “Modify records” permission to change data.');
        $this->data('changes', ['changes' => [['type' => 'delete', 'key' => ['id' => 1]]]], $reader)->assertForbidden();
        $this->assertSame([], self::executedSql());
    }

    public function test_tables_without_a_usable_key_only_take_new_rows(): void
    {
        $this->markConnected();
        FakeDriver::$columns = [new ColumnInfo('code', 1, 'varchar(5)', true), new ColumnInfo('note', 2, 'text', true)];
        // A unique key on a NULLable column does not identify one row.
        FakeDriver::$indexes = [new IndexInfo('code_unique', ['code'], unique: true)];

        $this->data('rows')->assertOk()
            ->assertJsonPath('data.key', null)
            ->assertJsonPath('data.editing.insert', true)
            ->assertJsonPath('data.editing.update', false);
        $this->data('changes', ['changes' => [['type' => 'update', 'key' => ['code' => 'a'], 'values' => ['note' => 'x']]]])
            ->assertUnprocessable()->assertJsonPath('error.code', 'editing_not_allowed');

        // A unique key on NOT NULL columns does.
        FakeDriver::$columns[0] = new ColumnInfo('code', 1, 'varchar(5)', false);
        $this->data('rows', ['refresh' => true])->assertOk()->assertJsonPath('data.key', ['code']);
    }

    public function test_changes_are_applied_in_one_transaction(): void
    {
        $this->markConnected();

        $this->data('changes', ['changes' => [
            ['type' => 'insert', 'values' => ['note' => '']],
            ['type' => 'update', 'key' => ['id' => 1], 'values' => ['note' => '  spaced ', 'id' => 10]],
            ['type' => 'delete', 'key' => ['id' => 2]],
        ]])->assertOk()->assertJson(['data' => ['inserted' => 1, 'updated' => 1, 'deleted' => 1]]);

        $this->assertSame([
            'CHANGE insert orders [[],{"note":""}]',
            'CHANGE update orders [{"id":1},{"note":"  spaced ","id":10}]',
            'CHANGE delete orders [{"id":2},[]]',
        ], self::executedSql(), 'Empty and padded strings are kept as typed.');
        $this->assertSame(['begin', 'commit'], array_values(array_intersect(FakeDriver::$log, ['begin', 'commit', 'rollback'])));
    }

    public function test_a_dry_run_only_previews(): void
    {
        $this->markConnected();

        $this->data('changes', ['dryRun' => true, 'changes' => [['type' => 'delete', 'key' => ['id' => 2]]]])->assertOk()
            ->assertJsonPath('data.preview', ['PREVIEW CHANGE delete orders [{"id":2},[]]']);
        $this->assertSame([], self::executedSql());
        $this->assertNotContains('begin', FakeDriver::$log);
    }

    public function test_a_row_that_is_gone_rolls_everything_back(): void
    {
        $this->markConnected();
        FakeDriver::$queryResults['CHANGE update orders [{"id":7},{"note":"x"}]'] = QueryResult::affected(0, 0.0);
        FakeDriver::$keyCount = 0;

        $this->data('changes', ['changes' => [
            ['type' => 'insert', 'values' => ['note' => 'new']],
            ['type' => 'update', 'key' => ['id' => 7], 'values' => ['note' => 'x']],
            ['type' => 'delete', 'key' => ['id' => 2]],
        ]])->assertUnprocessable()
            ->assertJsonPath('error.code', 'row_not_found')
            ->assertJsonPath('error.index', 1);

        $this->assertCount(2, self::executedSql(), 'Stops at the failing change.');
        $this->assertSame(['begin', 'count-key', 'rollback'], array_values(array_intersect(FakeDriver::$log, ['begin', 'commit', 'rollback', 'count-key'])));
    }

    public function test_an_update_that_changed_nothing_still_counts_when_its_row_exists(): void
    {
        $this->markConnected();
        FakeDriver::$changeAffected = 0;

        $this->data('changes', ['changes' => [['type' => 'update', 'key' => ['id' => 1], 'values' => ['note' => 'a']]]])
            ->assertOk()->assertJsonPath('data.updated', 1);
    }

    public function test_a_key_matching_several_rows_or_a_database_error_rolls_back(): void
    {
        $this->markConnected();
        FakeDriver::$changeAffected = 2;

        $this->data('changes', ['changes' => [['type' => 'delete', 'key' => ['id' => 1]]]])
            ->assertUnprocessable()->assertJsonPath('error.code', 'key_not_unique');

        FakeDriver::$changeAffected = 1;
        FakeDriver::$queryResults['CHANGE insert orders [[],{"note":"dup"}]'] = new QueryExecutionException('Duplicate entry', sqlState: '23000');

        $this->data('changes', ['changes' => [['type' => 'insert', 'values' => ['note' => 'dup']]]])->assertUnprocessable()
            ->assertJsonPath('error.message', 'Duplicate entry')
            ->assertJsonPath('error.sqlState', '23000')
            ->assertJsonPath('error.index', 0);
        $this->assertNotContains('commit', FakeDriver::$log);
    }

    public function test_values_the_engine_would_change_are_refused_before_anything_runs(): void
    {
        $this->markConnected();
        FakeDriver::$valueProblems = ['漢' => '“漢” cannot be stored in a column with collation Latin1_General_CI_AS.'];
        $changes = ['changes' => [
            ['type' => 'update', 'key' => ['id' => 1], 'values' => ['note' => 'fine']],
            ['type' => 'insert', 'values' => ['note' => '漢', 'id' => 3]],
        ]];

        foreach ([false, true] as $dryRun) {
            $this->data('changes', $changes + ['dryRun' => $dryRun])->assertUnprocessable()
                ->assertJsonPath('error.code', 'invalid_changes')
                ->assertJsonPath('error.message', 'Change 2: column "note": “漢” cannot be stored in a column with collation Latin1_General_CI_AS.');
        }

        $this->assertSame([], self::executedSql());
        $this->assertNotContains('begin', FakeDriver::$log);
        $this->assertSame([['note', 'fine'], ['note', '漢']], array_slice(FakeDriver::$valueChecks, 0, 2), 'Text values are checked in order; the id is not text.');
    }

    public function test_columns_the_engine_cannot_write_are_read_only(): void
    {
        $this->markConnected();
        FakeDriver::$readOnlyReasons = ['varchar(50)' => 'xml'];

        $this->data('rows')->assertOk()
            ->assertJsonPath('data.columns.0.readOnly', null)
            ->assertJsonPath('data.columns.1.readOnly', 'xml');

        $this->data('changes', ['changes' => [['type' => 'update', 'key' => ['id' => 1], 'values' => ['note' => 'x']]]])
            ->assertUnprocessable()
            ->assertJsonPath('error.message', 'Change 1: column "note" cannot be edited here (xml).');
        $this->assertSame([], self::executedSql());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidChanges(): array
    {
        return [
            'wrong key' => [['type' => 'update', 'key' => ['note' => 'a'], 'values' => ['note' => 'b']]],
            'partial key' => [['type' => 'delete', 'key' => ['id' => 1, 'note' => 'a']]],
            'unknown column' => [['type' => 'insert', 'values' => ['nope' => 1]]],
            'binary column' => [['type' => 'update', 'key' => ['id' => 1], 'values' => ['doc' => 'x']]],
            'generated column' => [['type' => 'insert', 'values' => ['total' => 3]]],
        ];
    }

    /**
     * @param  array<string, mixed>  $change
     */
    #[DataProvider('invalidChanges')]
    public function test_changes_must_fit_the_table(array $change): void
    {
        $this->markConnected();

        $this->data('changes', ['changes' => [$change]])->assertUnprocessable()->assertJsonPath('error.code', 'invalid_changes');
        $this->assertSame([], self::executedSql());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function malformedChanges(): array
    {
        return [
            'no changes' => [['changes' => []]],
            'type' => [['changes' => [['type' => 'upsert', 'values' => ['note' => 'a']]]]],
            'update without key' => [['changes' => [['type' => 'update', 'values' => ['note' => 'a']]]]],
            'insert with key' => [['changes' => [['type' => 'insert', 'key' => ['id' => 1], 'values' => ['note' => 'a']]]]],
            'delete with values' => [['changes' => [['type' => 'delete', 'key' => ['id' => 1], 'values' => ['note' => 'a']]]]],
            'nested value' => [['changes' => [['type' => 'insert', 'values' => ['note' => ['x']]]]]],
            'too many' => [['changes' => array_fill(0, 1001, ['type' => 'insert', 'values' => []])]],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('malformedChanges')]
    public function test_change_requests_are_validated(array $payload): void
    {
        $this->markConnected();

        $this->data('changes', $payload)->assertUnprocessable()->assertJsonStructure(['errors']);
        $this->assertSame([], self::executedSql());
    }

    public function test_applied_changes_are_audited_without_values(): void
    {
        $this->markConnected();
        $log = [];
        Log::shouldReceive('channel')->andReturnSelf();
        Log::shouldReceive('info')->andReturnUsing(function (string $action, array $context) use (&$log): void {
            $log[] = [$action, $context];
        });

        $this->data('changes', ['changes' => [['type' => 'insert', 'values' => ['note' => 'TopSecretValue']]]])->assertOk();

        $entries = array_values(array_filter($log, static fn (array $entry): bool => $entry[0] === 'records.change'));
        $this->assertCount(1, $entries);
        $this->assertSame(['orders', 'applied', 1], [$entries[0][1]['table'], $entries[0][1]['status'], $entries[0][1]['inserted']]);
        $this->assertStringNotContainsString('TopSecretValue', (string) json_encode($log));
    }
}
