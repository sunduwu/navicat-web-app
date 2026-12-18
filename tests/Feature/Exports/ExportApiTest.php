<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Data\Database\Metadata\ColumnInfo;
use App\Data\Database\Metadata\IndexInfo;
use App\Data\Database\Metadata\TableInfo;
use App\Enums\DatabaseType;
use App\Enums\ExportFormat;
use App\Enums\ExportSourceKind;
use App\Enums\ExportStatus;
use App\Enums\Role;
use App\Jobs\RunExport;
use App\Models\DataExport;
use App\Models\User;
use App\Services\Database\DatabaseConnectionRegistry;
use App\Services\Export\ExportWorkerMonitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Tests\Fixtures\Drivers\FakeDriver;

/**
 * /api/connections/{id}/exports and /api/exports against a scripted fake driver.
 */
class ExportApiTest extends ExportTestCase
{
    /** @var list<array{string, array<string, mixed>}> */
    private array $audit = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        FakeDriver::$tables = [new TableInfo('orders', rowEstimate: 40), new TableInfo('items', rowEstimate: 2)];
        FakeDriver::$columns = [new ColumnInfo('id', 1, 'int', false), new ColumnInfo('note', 2, 'text', true)];
        FakeDriver::$indexes = [new IndexInfo('PRIMARY', ['id'], true, true)];
        $this->app->make(DatabaseConnectionRegistry::class)->markConnected($this->user->id, $this->profile, 'fake', false);
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $payload
     * @return TestResponse<JsonResponse>
     */
    private function create(array $source = ['kind' => 'table', 'table' => 'orders'], array $payload = []): TestResponse
    {
        return $this->actingAs($this->user)->postJson("/api/connections/{$this->profile->id}/exports", $payload + ['database' => 'shop', 'format' => 'csv', 'source' => $source]);
    }

    private function recordAudit(): void
    {
        $logger = new class($this->audit) extends NullLogger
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
        Log::shouldReceive('channel')->with('audit')->andReturn($logger);
        Log::shouldReceive('error', 'warning', 'info')->andReturnNull();
        $this->assertInstanceOf(LoggerInterface::class, $logger);
    }

    public function test_a_table_export_is_queued(): void
    {
        $response = $this->create(
            ['kind' => 'table', 'table' => 'orders', 'columns' => ['id'], 'sort' => [['column' => 'id', 'direction' => 'asc']], 'search' => ' a '],
            ['options' => ['delimiter' => "\t", 'nullText' => ' ', 'header' => false]],
        )->assertCreated();

        $export = DataExport::query()->sole();
        $response->assertExactJson(['data' => [
            'id' => $export->id, 'name' => 'orders', 'fileName' => 'orders.csv', 'connectionId' => $this->profile->id, 'connectionName' => $this->profile->name,
            'format' => 'csv', 'status' => 'queued', 'tablesTotal' => 1, 'tablesDone' => 0, 'rowsWritten' => 0, 'rowsEstimate' => null, 'bytesWritten' => 0,
            'warnings' => [], 'error' => null, 'cancelRequested' => false, 'silentSeconds' => null,
            'createdAt' => $export->created_at->toIso8601String(), 'finishedAt' => null, 'expiresAt' => null,
        ]]);
        $this->assertSame($this->user->id, $export->user_id);
        $this->assertSame(['delimiter' => "\t", 'nullText' => ' ', 'header' => false], $export->options);
        $this->assertSame(' a ', $export->source['search'] ?? null);
        $this->assertSame(['orders'], $export->source['tables'] ?? null);
        Queue::assertPushedOn('exports', RunExport::class, static fn (RunExport $job): bool => $job->exportId === $export->id && $job->connection === 'exports');
    }

    public function test_the_estimate_is_given_for_whole_tables_only(): void
    {
        $this->create()->assertJsonPath('data.rowsEstimate', 40);
        $this->create(['kind' => 'tables', 'tables' => ['orders', 'items']])->assertJsonPath('data.rowsEstimate', 42)->assertJsonPath('data.fileName', 'shop.zip')->assertJsonPath('data.tablesTotal', 2);
        $this->create(['kind' => 'rows', 'table' => 'orders', 'keys' => [['id' => 1], ['id' => 2]]])->assertJsonPath('data.rowsEstimate', 2);
    }

    public function test_a_query_export_keeps_its_sql_private(): void
    {
        $this->recordAudit();
        $response = $this->create(['kind' => 'query', 'sql' => " SELECT 'secret_marker' ;\n", 'name' => 'My report'])->assertCreated()->assertJsonPath('data.fileName', 'My report.csv');

        $this->assertStringNotContainsString('secret_marker', (string) $response->getContent());
        $this->assertSame("SELECT 'secret_marker'", DataExport::query()->sole()->source['sql'] ?? null);
        Queue::assertPushed(RunExport::class, static fn (RunExport $job): bool => ! str_contains(serialize($job), 'secret_marker'));
        $entry = $this->audit[0];
        $this->assertSame('export.create', $entry[0]);
        $this->assertSame(hash('sha256', "SELECT 'secret_marker'"), $entry[1]['sql_sha256']);
        $this->assertStringNotContainsString('secret_marker', (string) json_encode($this->audit));
    }

    public function test_filter_values_and_keys_are_not_audited(): void
    {
        $this->recordAudit();
        $this->create(['kind' => 'table', 'table' => 'orders', 'search' => 'private_a', 'filter' => ['conditions' => [['column' => 'note', 'operator' => 'eq', 'value' => 'private_b']]]])->assertCreated();
        $this->create(['kind' => 'rows', 'table' => 'orders', 'keys' => [['id' => 'private_c']]])->assertCreated();

        $this->assertStringNotContainsString('private_', (string) json_encode($this->audit));
        $this->assertSame('orders', $this->audit[0][1]['tables']);
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>, string}>
     */
    public static function rejected(): array
    {
        $query = ['kind' => 'query', 'sql' => 'SELECT 1'];

        return [
            'two statements' => [['kind' => 'query', 'sql' => 'SELECT 1; SELECT 2'], [], 'one_statement_only'],
            'no statement' => [['kind' => 'query', 'sql' => '-- nothing'], [], 'one_statement_only'],
            'unknown table' => [['kind' => 'table', 'table' => 'nope'], [], 'unknown_table'],
            'unknown among several' => [['kind' => 'tables', 'tables' => ['orders', 'nope']], [], 'unknown_table'],
            'unknown column' => [['kind' => 'table', 'table' => 'orders', 'columns' => ['nope']], [], 'unknown_column'],
            'unknown sort column' => [['kind' => 'table', 'table' => 'orders', 'sort' => [['column' => 'nope', 'direction' => 'asc']]], [], 'unknown_column'],
            'unknown filter column' => [['kind' => 'table', 'table' => 'orders', 'filter' => ['conditions' => [['column' => 'nope', 'operator' => 'is_null']]]], [], 'unknown_column'],
            'wrong key' => [['kind' => 'rows', 'table' => 'orders', 'keys' => [['note' => 'x']]], [], 'invalid_keys'],
            'too many rows' => [['kind' => 'rows', 'table' => 'orders', 'keys' => array_map(static fn (int $id): array => ['id' => $id], range(1, 5001))], [], 'too_many_rows'],
            'too many tables' => [['kind' => 'tables', 'tables' => array_map(static fn (int $n): string => 't'.$n, range(1, 201))], [], 'too_many_tables'],
            'no target table' => [$query, ['format' => 'sql'], 'options.targetTable'],
            'structure of a query' => [$query, ['format' => 'sql', 'options' => ['targetTable' => 't', 'dropTables' => true]], 'options.dropTables'],
            'target of a table' => [['kind' => 'table', 'table' => 'orders'], ['format' => 'sql', 'options' => ['targetTable' => 't']], 'options.targetTable'],
            'another format\'s option' => [['kind' => 'table', 'table' => 'orders'], ['format' => 'json', 'options' => ['delimiter' => ',']], 'options'],
            'option of xml' => [['kind' => 'table', 'table' => 'orders'], ['format' => 'xml', 'options' => ['header' => true]], 'options'],
            'bad delimiter' => [['kind' => 'table', 'table' => 'orders'], ['options' => ['delimiter' => '"']], 'options.delimiter'],
            'columns with structure' => [['kind' => 'table', 'table' => 'orders', 'columns' => ['id']], ['format' => 'sql'], 'source.columns'],
            'bad format' => [['kind' => 'table', 'table' => 'orders'], ['format' => 'exe'], 'format'],
            'another kind\'s field' => [['kind' => 'table', 'table' => 'orders', 'sql' => 'SELECT 1'], [], 'source'],
            'no columns' => [['kind' => 'table', 'table' => 'orders', 'columns' => []], [], 'source.columns'],
            'no database' => [['kind' => 'table', 'table' => 'orders'], ['database' => null], 'database'],
        ];
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('rejected')]
    public function test_requests_that_cannot_work_are_refused(array $source, array $payload, string $code): void
    {
        $response = $this->create($source, $payload)->assertUnprocessable();
        $response->json('error.code') === null ? $response->assertJsonValidationErrors([$code]) : $response->assertJsonPath('error.code', $code);
        Queue::assertNothingPushed();
        $this->assertSame(0, DataExport::query()->count());
    }

    public function test_chosen_rows_need_a_key(): void
    {
        FakeDriver::$indexes = [];
        $this->create(['kind' => 'rows', 'table' => 'orders', 'keys' => [['id' => 1]]])->assertUnprocessable()->assertJsonPath('error.code', 'no_row_key');
    }

    public function test_pending_exports_are_limited(): void
    {
        $this->export();
        $this->export(['status' => ExportStatus::Running]);
        $this->export(['status' => ExportStatus::Completed]);
        $this->create()->assertCreated();
        $this->create()->assertUnprocessable()->assertJsonPath('error.code', 'too_many_exports');
    }

    public function test_the_connection_must_be_open(): void
    {
        $this->app->make(DatabaseConnectionRegistry::class)->markDisconnected($this->user->id, $this->profile->id);
        $this->create()->assertStatus(409)->assertJsonPath('error.code', 'not_connected');
        $this->create(['kind' => 'query', 'sql' => 'SELECT 1'])->assertStatus(409);
    }

    public function test_guests_and_unpermitted_users_are_refused(): void
    {
        $export = $this->export(['status' => ExportStatus::Completed]);
        $routes = [
            ['post', "/api/connections/{$this->profile->id}/exports"], ['get', '/api/exports'], ['post', "/api/exports/{$export->id}/cancel"],
            ['get', "/api/exports/{$export->id}/download"], ['delete', "/api/exports/{$export->id}"],
        ];

        foreach ($routes as [$method, $url]) {
            $this->json($method, $url)->assertUnauthorized();
        }

        $this->user->forceFill(['role' => Role::ReadOnly])->save();

        foreach ($routes as [$method, $url]) {
            $payload = $method === 'post' ? ['database' => 'shop', 'format' => 'csv', 'source' => ['kind' => 'table', 'table' => 'orders']] : [];
            $this->actingAs($this->user)->json($method, $url, $payload)->assertForbidden();
        }
    }

    public function test_a_query_export_needs_permission_to_run_sql(): void
    {
        Gate::before(static fn (User $user, string $ability): ?bool => $ability === 'sql.execute' ? false : null);
        $this->create(['kind' => 'query', 'sql' => 'SELECT 1'])->assertForbidden();
        $this->create()->assertCreated();
    }

    public function test_query_exports_are_refused_on_sql_server(): void
    {
        $this->profile->forceFill(['type' => DatabaseType::SQLServer, 'port' => 1433])->save();

        $this->create(['kind' => 'query', 'sql' => 'SELECT 1'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'query_export_unsupported')
            ->assertJsonPath('error.message', 'Microsoft SQL Server cannot run a statement in read-only mode, so query results cannot be exported. Export the tables instead.');
        $this->assertSame(0, DataExport::query()->count());
    }

    public function test_other_users_exports_do_not_exist(): void
    {
        $other = DataExport::factory()->create(['status' => ExportStatus::Completed]);
        $this->actingAs($this->user);
        $this->postJson("/api/exports/{$other->id}/cancel")->assertNotFound();
        $this->getJson("/api/exports/{$other->id}/download")->assertNotFound();
        $this->deleteJson("/api/exports/{$other->id}")->assertNotFound();
        $this->getJson('/api/exports')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/connections/{$other->connection_profile_id}/exports", [])->assertNotFound();
    }

    public function test_the_list_shows_recent_exports_and_the_worker(): void
    {
        $old = $this->export(['status' => ExportStatus::Failed]);
        $old->forceFill(['error_code' => 'query_failed', 'error_message' => 'No.', 'created_at' => now()->subHour(), 'warnings' => ['w']])->save();
        $running = $this->export(['status' => ExportStatus::Running, 'source' => ['sql' => 'secret_marker']]);
        $running->forceFill(['heartbeat_at' => now()->subSeconds(130)])->save();
        $this->app->make(ExportWorkerMonitor::class)->beat();

        $response = $this->actingAs($this->user)->getJson('/api/exports')->assertOk()
            ->assertJsonPath('data.0.id', $running->id)->assertJsonPath('data.0.silentSeconds', 130)
            ->assertJsonPath('data.1.error', ['code' => 'query_failed', 'message' => 'No.'])->assertJsonPath('data.1.warnings', ['w'])
            ->assertJsonPath('worker.status', 'online');
        $this->assertStringNotContainsString('secret_marker', (string) $response->getContent());
    }

    public function test_the_list_ends_exports_whose_worker_stopped(): void
    {
        $this->export(['status' => ExportStatus::Running])->forceFill(['heartbeat_at' => now()->subDay()])->save();
        $this->actingAs($this->user)->getJson('/api/exports')->assertJsonPath('data.0.status', 'failed')->assertJsonPath('data.0.error.code', 'worker_stopped');
    }

    public function test_cancelling(): void
    {
        $this->actingAs($this->user);
        $queued = $this->export();
        $this->postJson("/api/exports/{$queued->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

        $running = $this->export(['status' => ExportStatus::Running]);
        $running->forceFill(['heartbeat_at' => now(), 'session_id' => '77'])->save();
        $this->postJson("/api/exports/{$running->id}/cancel")->assertOk()->assertJsonPath('data.status', 'running')->assertJsonPath('data.cancelRequested', true);
        $this->assertSame(['77'], FakeDriver::$cancelled);

        $silent = $this->export(['status' => ExportStatus::Running]);
        $silent->forceFill(['heartbeat_at' => now()->subSeconds(121), 'file_path' => 'silent.csv', 'session_id' => '79'])->save();
        Storage::disk('exports')->put('silent.csv.part', 'x');
        $this->postJson("/api/exports/{$silent->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame([], $this->files());
        $this->assertSame(['77', '79'], FakeDriver::$cancelled, 'It may only be busy with a slow statement.');

        $this->postJson("/api/exports/{$queued->id}/cancel")->assertStatus(409)->assertJsonPath('error.code', 'already_finished');
    }

    public function test_deleting_a_connection_cancels_its_exports(): void
    {
        $this->user->forceFill(['role' => Role::DatabaseAdministrator])->save();
        $queued = $this->export();
        $running = $this->export(['status' => ExportStatus::Running]);
        $running->forceFill(['heartbeat_at' => now(), 'session_id' => '78'])->save();

        $this->actingAs($this->user)->deleteJson("/api/connections/{$this->profile->id}")->assertSuccessful();

        $this->assertSame(ExportStatus::Cancelled, $queued->refresh()->status);
        $this->assertTrue($running->refresh()->cancel_requested);
        $this->assertSame(['78'], FakeDriver::$cancelled);
    }

    public function test_pointing_a_connection_at_another_server_cancels_its_exports(): void
    {
        $this->user->forceFill(['role' => Role::DatabaseAdministrator])->save();
        $this->actingAs($this->user);
        $queued = $this->export();
        $running = $this->export(['status' => ExportStatus::Running]);
        $running->forceFill(['heartbeat_at' => now(), 'session_id' => '78'])->save();
        $settings = ['name' => 'Renamed', 'type' => 'mysql', 'host' => $this->profile->host, 'port' => $this->profile->port, 'username' => $this->profile->username];

        $this->putJson("/api/connections/{$this->profile->id}", $settings)->assertSuccessful();
        $this->assertSame(ExportStatus::Queued, $queued->refresh()->status);

        $this->putJson("/api/connections/{$this->profile->id}", ['host' => 'other.example.test'] + $settings)->assertSuccessful();
        $this->assertSame(ExportStatus::Cancelled, $queued->refresh()->status);
        $this->assertTrue($running->refresh()->cancel_requested);
        $this->assertSame(['78'], FakeDriver::$cancelled);
    }

    private function completed(string $name = 'orders', string $content = "id\r\n"): DataExport
    {
        $export = $this->export(['status' => ExportStatus::Completed, 'name' => $name]);
        $export->forceFill(['file_path' => 'abc.csv', 'expires_at' => now()->addHour()])->save();
        Storage::disk('exports')->put('abc.csv', $content);

        return $export;
    }

    public function test_downloading(): void
    {
        $this->actingAs($this->user);
        $this->getJson("/api/exports/{$this->export()->id}/download")->assertStatus(409)->assertJsonPath('error.code', 'not_ready');

        $export = $this->completed('Ñandú 100% "日本"');
        $response = $this->get("/api/exports/{$export->id}/download")->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame("id\r\n", $response->streamedContent() ?: file_get_contents(Storage::disk('exports')->path('abc.csv')));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment;', $disposition);
        $this->assertStringContainsString("filename*=utf-8''".rawurlencode('Ñandú 100% _日本_.csv'), $disposition);

        $this->travel(2)->hours();
        $this->getJson("/api/exports/{$export->id}/download")->assertStatus(410)->assertJsonPath('error.code', 'expired');
        $this->getJson('/api/exports')->assertJsonPath('data.0.status', 'expired');
    }

    public function test_a_missing_file_is_gone(): void
    {
        $export = $this->completed();
        Storage::disk('exports')->delete('abc.csv');
        $this->actingAs($this->user)->getJson("/api/exports/{$export->id}/download")->assertStatus(410);
    }

    public function test_deleting(): void
    {
        $this->actingAs($this->user);
        $running = $this->export(['status' => ExportStatus::Running, 'source_kind' => ExportSourceKind::Table, 'format' => ExportFormat::Csv]);
        $this->deleteJson("/api/exports/{$running->id}")->assertStatus(409)->assertJsonPath('error.code', 'still_running');

        $export = $this->completed();
        $this->deleteJson("/api/exports/{$export->id}")->assertNoContent();
        $this->assertSame([], $this->files());
        $this->assertNull($export->fresh());
    }
}
