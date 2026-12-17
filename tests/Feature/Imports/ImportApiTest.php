<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Data\Database\Import\ImportColumn;
use App\Data\Database\Import\ImportTable;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Enums\ImportFormat;
use App\Enums\ImportStatus;
use App\Enums\ImportValueKind;
use App\Enums\Role;
use App\Jobs\InspectImport;
use App\Jobs\RunImport;
use App\Models\ConnectionProfile;
use App\Models\DataImport;
use App\Models\User;
use App\Services\Database\DatabaseConnectionRegistry;
use App\Services\Import\ImportStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\Drivers\FakeDriver;

/**
 * /api/connections/{id}/imports and /api/imports against a scripted fake driver.
 */
final class ImportApiTest extends ImportTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->recordAudit();
        $this->app->make(DatabaseConnectionRegistry::class)->markConnected($this->user->id, $this->profile, 'fake', false);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return TestResponse<JsonResponse>
     */
    private function create(array $payload = []): TestResponse
    {
        return $this->actingAs($this->user)->postJson("/api/connections/{$this->profile->id}/imports", $payload + [
            'name' => 'people.csv',
            'size' => 12,
            'format' => 'csv',
            'target' => ['database' => 'shop', 'schema' => null, 'table' => 'people'],
        ]);
    }

    /**
     * @return TestResponse<JsonResponse>
     */
    private function piece(DataImport $import, int $offset, string $bytes): TestResponse
    {
        return $this->actingAs($this->user)->call('PUT', "/api/imports/{$import->id}/file?offset={$offset}", [], [], [], [
            'CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_ACCEPT' => 'application/json',
        ], $bytes);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function created(array $payload = []): DataImport
    {
        return DataImport::query()->findOrFail((string) $this->create($payload)->assertCreated()->json('data.id'));
    }

    private static function people(bool $transactional = true): ImportTable
    {
        return new ImportTable(new TableReference('people', null, 'shop'), [
            new ImportColumn('id', 'int', ImportValueKind::Integer, null, false, false, false),
            new ImportColumn('name', 'varchar(50)', ImportValueKind::Text, null, true, false, false),
            new ImportColumn('total', 'int', ImportValueKind::Integer, null, true, false, true),
            new ImportColumn('note', 'text', ImportValueKind::Text, null, false, true, false),
        ], [['id']], $transactional);
    }

    /**
     * A ready import, inspected against people().
     *
     * @param  array<string, mixed>  $inspection
     */
    private function ready(array $inspection = [], ImportFormat $format = ImportFormat::Csv, ?string $table = 'people', bool $transactional = true): DataImport
    {
        $import = $this->import(['status' => ImportStatus::Ready, 'format' => $format, 'target' => ['database' => 'shop', 'schema' => null, 'table' => $table]]);
        $people = self::people($transactional);
        $import->forceFill([
            'file_path' => 'f'.$import->id,
            'options' => ['reader' => ['delimiter' => ';']],
            'inspection' => $inspection + [
                'fields' => [['name' => 'id', 'type' => 'integer'], ['name' => 'name', 'type' => 'text'], ['name' => 'secret_marker', 'type' => 'text']],
                'rows' => [['1', 'a', 'secret_marker_value']],
                'sheets' => [],
                'table' => $table === null ? null : [
                    'columns' => array_map(static fn (ImportColumn $column): array => ['name' => $column->name, 'dataType' => $column->dataType, 'kind' => $column->kind->value, 'nullable' => $column->nullable, 'hasDefault' => $column->hasDefault, 'generated' => $column->generated], $people->columns),
                    'keys' => $people->keys,
                    'transactional' => $people->transactional,
                    'version' => $people->version(),
                ],
                'badRows' => [],
                'error' => null,
            ],
        ])->save();
        Storage::disk('imports')->put('f'.$import->id, 'x');

        return $import;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<JsonResponse>
     */
    private function start(DataImport $import, array $body = []): TestResponse
    {
        return $this->actingAs($this->user)->postJson("/api/imports/{$import->id}/start", $body + [
            'mappings' => [['field' => 'id', 'column' => 'id'], ['field' => 'name', 'column' => 'name']],
            'newTable' => null,
            'duplicates' => 'report',
            'key' => null,
            'badRows' => 'stop',
            'maxBadRows' => 1000,
            'dateOrder' => 'iso',
            'acceptNoRollback' => false,
        ]);
    }

    public function test_an_import_is_created_uploaded_and_inspected(): void
    {
        $response = $this->create(['size' => 12])->assertCreated();
        $import = DataImport::query()->findOrFail((string) $response->json('data.id'));

        $response->assertJsonPath('data.status', 'uploading')
            ->assertJsonPath('data.name', 'people.csv')
            ->assertJsonPath('data.positionName', 'line')
            ->assertJsonPath('data.target', ['database' => 'shop', 'schema' => null, 'table' => 'people'])
            ->assertJsonPath('data.fileBytes', 12)
            ->assertJsonPath('data.receivedBytes', 0);
        $this->assertSame(['import_id' => $import->id, 'connection_id' => $this->profile->id, 'database' => 'shop', 'schema' => null, 'table' => 'people', 'format' => 'csv', 'bytes' => 12, 'status' => 'uploading'], array_intersect_key($this->audited('import.create'), array_flip(['import_id', 'connection_id', 'database', 'schema', 'table', 'format', 'bytes', 'status'])));

        $this->piece($import, 0, "id,name\n")->assertOk()->assertJsonPath('data.receivedBytes', 8);
        $this->piece($import, 0, "id,name\n")->assertOk()->assertJsonPath('data.receivedBytes', 8);
        $this->piece($import, 8, "1,a\n")->assertOk()->assertJsonPath('data.receivedBytes', 12);
        $this->assertSame("id,name\n1,a\n", Storage::disk('imports')->get((string) $import->refresh()->file_path));

        $this->actingAs($this->user)->postJson("/api/imports/{$import->id}/inspect", ['delimiter' => "\t", 'header' => true, 'encoding' => 'utf-8', 'nullText' => ' '])
            ->assertOk()->assertJsonPath('data.status', 'inspecting');
        $this->assertSame(['delimiter' => "\t", 'header' => true, 'encoding' => 'utf-8', 'nullText' => ' ', 'undoFormulaProtection' => false, 'sheet' => null], $import->refresh()->options['reader'] ?? null);
        Queue::assertPushedOn('exports', InspectImport::class, static fn (InspectImport $job): bool => $job->importId === $import->id && $job->connection === 'exports');
    }

    public function test_pieces_must_come_in_order(): void
    {
        $import = $this->created();

        $this->piece($import, 4, 'abcd')->assertStatus(409)->assertJsonPath('error.code', 'upload_offset');
        $this->piece($import, 0, str_repeat('x', 13))->assertStatus(422)->assertJsonPath('error.code', 'upload_too_long');
        $this->piece($import, 0, str_repeat('x', 12))->assertOk();
        $this->piece($import, 12, 'x')->assertStatus(422);
    }

    public function test_a_piece_over_the_limit_is_refused(): void
    {
        $this->importLimits(maxPieceBytes: 4);
        $import = $this->created();

        $this->piece($import, 0, 'abcde')->assertStatus(413)->assertJsonPath('error.code', 'piece_too_large');
    }

    public function test_a_file_over_the_limit_is_refused(): void
    {
        $this->create(['size' => 1073741825])->assertStatus(422);
        $this->assertSame(0, DataImport::query()->count());
    }

    public function test_the_number_of_unfinished_imports_is_limited(): void
    {
        $this->create()->assertCreated();
        $this->create()->assertCreated();
        $this->create()->assertCreated();
        $this->create()->assertStatus(422)->assertJsonPath('error.code', 'too_many_imports');
    }

    public function test_the_connection_must_be_open(): void
    {
        $this->app->make(DatabaseConnectionRegistry::class)->markDisconnected($this->user->id, $this->profile->id);

        $this->create()->assertStatus(409)->assertJsonPath('error.code', 'not_connected');
    }

    public function test_permissions_are_checked(): void
    {
        $this->user->forceFill(['role' => Role::Developer])->save(); // no data.import
        $this->create()->assertForbidden();

        $this->user->forceFill(['role' => Role::DatabaseAdministrator])->save();
        $other = ConnectionProfile::factory()->create();
        $this->actingAs($this->user)->postJson("/api/connections/{$other->id}/imports", ['name' => 'a.csv', 'size' => 1, 'format' => 'csv', 'target' => ['database' => 'shop', 'table' => 'people']])->assertNotFound();
    }

    public function test_an_unknown_engine_feature_is_reported(): void
    {
        $this->app->make(DatabaseConnectionRegistry::class)->markConnected($this->user->id, $this->profile, 'fake', false);
        $this->create(['format' => 'xlsx', 'target' => ['database' => 'shop', 'table' => null]])->assertCreated();
        $this->create(['format' => 'nope'])->assertStatus(422);
    }

    public function test_another_users_import_is_not_found(): void
    {
        $other = DataImport::factory()->create();

        $this->actingAs($this->user)->getJson("/api/imports/{$other->id}")->assertNotFound();
        $this->piece($other, 0, 'x')->assertNotFound();
        $this->actingAs($this->user)->postJson("/api/imports/{$other->id}/cancel")->assertNotFound();
        $this->actingAs($this->user)->deleteJson("/api/imports/{$other->id}")->assertNotFound();
        $this->actingAs($this->user)->get("/api/imports/{$other->id}/rejected")->assertNotFound();
    }

    public function test_inspecting_needs_the_whole_file_and_no_worker_on_it(): void
    {
        $import = $this->created();
        $this->piece($import, 0, 'abc')->assertOk();

        $this->actingAs($this->user)->postJson("/api/imports/{$import->id}/inspect", [])->assertStatus(409)->assertJsonPath('error.code', 'upload_incomplete');

        $import->forceFill(['status' => ImportStatus::Queued])->save();
        $this->actingAs($this->user)->postJson("/api/imports/{$import->id}/inspect", [])->assertStatus(409)->assertJsonPath('error.code', 'busy');
    }

    public function test_a_ready_import_can_be_inspected_again(): void
    {
        $import = $this->ready();

        $this->actingAs($this->user)->postJson("/api/imports/{$import->id}/inspect", ['sheet' => 'Two'])->assertOk();

        $import->refresh();
        $this->assertSame([ImportStatus::Inspecting, null, null], [$import->status, $import->inspection, $import->heartbeat_at]);
    }

    public function test_show_has_the_inspection_and_the_list_has_no_values(): void
    {
        $import = $this->ready();
        $import->forceFill(['bad_rows' => [['position' => 3, 'column' => 'id', 'reason' => '“secret_marker” is not a whole number.']]])->save();

        $this->actingAs($this->user)->getJson("/api/imports/{$import->id}")->assertOk()
            ->assertJsonPath('data.inspection.rows.0.2', 'secret_marker_value')
            ->assertJsonPath('data.badRows.0.position', 3);

        $list = $this->actingAs($this->user)->getJson('/api/imports')->assertOk();
        $list->assertJsonPath('data.0.id', $import->id)->assertJsonStructure(['worker' => ['status', 'extensions']]);
        $this->assertStringNotContainsString('secret_marker', (string) $list->getContent());
    }

    public function test_a_start_queues_the_import(): void
    {
        $import = $this->ready();

        $this->start($import, ['badRows' => 'skip', 'maxBadRows' => 5, 'dateOrder' => 'dmy'])->assertOk()->assertJsonPath('data.status', 'queued');

        $plan = $import->refresh()->options['plan'] ?? [];
        $this->assertSame([[['field' => 'id', 'column' => 'id'], ['field' => 'name', 'column' => 'name']], self::people()->version(), true, 5, 'dmy', ['delimiter' => ';']], [$plan['mappings'], $plan['tableVersion'], $plan['skipBadRows'], $plan['maxBadRows'], $plan['dateOrder'], $plan['reader']]);
        Queue::assertPushedOn('exports', RunImport::class, static fn (RunImport $job): bool => $job->importId === $import->id);
        $this->assertStringNotContainsString('secret_marker', (string) json_encode($this->audit));
    }

    public function test_starting_twice_queues_one_job(): void
    {
        $import = $this->ready();

        $this->start($import)->assertOk();
        $this->start($import)->assertStatus(409)->assertJsonPath('error.code', 'not_ready');

        Queue::assertPushed(RunImport::class, 1);
    }

    public function test_cancel_wins_over_a_start_in_progress(): void
    {
        $import = $this->ready();
        // Another request cancels it between the checks and the update.
        DB::listen(static function ($query) use ($import): void {
            if (str_contains($query->sql, 'select') && str_contains($query->sql, 'data_imports')) {
                DataImport::query()->whereKey($import->id)->where('status', ImportStatus::Ready->value)->update(['status' => ImportStatus::Cancelled->value]);
            }
        });

        $this->start($import)->assertStatus(409);
        Queue::assertNotPushed(RunImport::class);
    }

    public function test_a_start_is_checked_against_the_inspection(): void
    {
        $import = $this->ready();
        $mapped = static fn (array ...$pairs): array => ['mappings' => array_map(static fn (array $pair): array => ['field' => $pair[0], 'column' => $pair[1]], $pairs)];

        $this->start($import, $mapped(['nope', 'id']))->assertStatus(422)->assertJsonPath('error.code', 'invalid_mapping');
        $this->start($import, $mapped(['id', 'nope']))->assertStatus(422)->assertJsonPath('error.code', 'invalid_mapping');
        $this->start($import, $mapped(['id', 'id'], ['name', 'id']))->assertStatus(422)->assertJsonPath('error.code', 'invalid_mapping');
        $this->start($import, $mapped(['id', 'id'], ['name', 'total']))->assertStatus(422)->assertJsonPath('error.code', 'invalid_mapping');
        $this->start($import, ['mappings' => []])->assertStatus(422);
        $this->start($import, $mapped(['name', 'name']))->assertStatus(422)->assertJsonPath('error.code', 'required_column')
            ->assertJsonPath('error.message', 'These columns need a value and have no default: “id”. Map a field to each of them.');
        $this->start($import, ['duplicates' => 'update', 'key' => ['name']])->assertStatus(422)->assertJsonPath('error.code', 'invalid_key');
        $this->start($import, ['duplicates' => 'keep', 'key' => null])->assertStatus(422)->assertJsonPath('error.code', 'invalid_key');
        $this->start($import, ['duplicates' => 'keep', 'key' => ['id']])->assertOk();
    }

    public function test_an_inspection_with_an_error_cannot_start(): void
    {
        $import = $this->ready(['error' => ['code' => 'invalid_format', 'message' => 'Not CSV.']]);

        $this->start($import)->assertStatus(409)->assertJsonPath('error.code', 'not_ready');
    }

    public function test_a_table_without_rollback_must_be_accepted(): void
    {
        $import = $this->ready(transactional: false);

        $this->start($import)->assertStatus(422)->assertJsonPath('error.code', 'no_rollback');
        $this->start($import, ['acceptNoRollback' => true])->assertOk();
    }

    public function test_a_new_table_needs_schema_modify_and_a_matching_definition(): void
    {
        $import = $this->ready(table: null);
        $definition = ['name' => 'fresh', 'columns' => [['name' => 'id', 'type' => 'bigint', 'default' => ['kind' => 'none']], ['name' => 'name', 'type' => 'text', 'nullable' => true, 'default' => ['kind' => 'none']]]];
        $body = ['newTable' => ['definition' => $definition, 'planHash' => (new SchemaChangePlan(['CREATE TABLE fresh'], [], true))->hash()]];

        $this->start($import, ['newTable' => null])->assertStatus(422)->assertJsonPath('error.code', 'invalid_plan');
        $this->start($import, ['mappings' => [['field' => 'id', 'column' => 'other']]] + $body)->assertStatus(422)->assertJsonPath('error.code', 'invalid_mapping');

        $this->user->forceFill(['role' => Role::Developer])->save();
        $this->start($import, $body)->assertForbidden();

        $this->user->forceFill(['role' => Role::DatabaseAdministrator])->save();
        $this->start($import, $body)->assertOk();
        $this->assertSame('fresh', $import->refresh()->options['plan']['newTable']['definition']['name'] ?? null);
    }

    public function test_an_sql_file_needs_sql_execute_and_schema_modify(): void
    {
        $import = $this->ready(format: ImportFormat::Sql, table: null);

        $this->actingAs($this->user)->postJson("/api/imports/{$import->id}/start", [])->assertOk()->assertJsonPath('data.status', 'queued');

        $other = $this->ready(format: ImportFormat::Sql, table: null);
        $this->user->forceFill(['role' => Role::Developer])->save();
        $this->actingAs($this->user)->postJson("/api/imports/{$other->id}/start", [])->assertForbidden();
    }

    public function test_cancel_and_delete(): void
    {
        $import = $this->ready();

        $this->actingAs($this->user)->deleteJson("/api/imports/{$import->id}")->assertStatus(409)->assertJsonPath('error.code', 'still_running');
        $this->actingAs($this->user)->postJson("/api/imports/{$import->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame([], $this->importFiles());
        $this->actingAs($this->user)->postJson("/api/imports/{$import->id}/cancel")->assertStatus(409);
        $this->actingAs($this->user)->deleteJson("/api/imports/{$import->id}")->assertNoContent();

        $this->assertNull(DataImport::query()->find($import->id));
        $this->assertSame($import->id, $this->audited('import.cancel')['import_id']);
        $this->assertSame($import->id, $this->audited('import.delete')['import_id']);
    }

    public function test_a_running_import_is_asked_to_stop(): void
    {
        $import = $this->ready();
        $import->forceFill(['status' => ImportStatus::Running, 'heartbeat_at' => now(), 'session_id' => '77'])->save();

        $this->actingAs($this->user)->postJson("/api/imports/{$import->id}/cancel")->assertOk()->assertJsonPath('data.cancelRequested', true);

        $this->assertSame(['77'], FakeDriver::$cancelled);
        $this->assertSame(ImportStatus::Running, $import->refresh()->status);
    }

    public function test_rejected_rows_are_downloaded_as_an_attachment(): void
    {
        $import = $this->import(['status' => ImportStatus::Completed]);
        $import->forceFill(['file_path' => 'f1', 'rejected_path' => 'f1.rejected.csv', 'expires_at' => now()->addHour()])->save();
        Storage::disk('imports')->put('f1.rejected.csv', "id,import_error\r\nx,bad\r\n");

        $response = $this->actingAs($this->user)->get("/api/imports/{$import->id}/rejected")->assertOk();

        $this->assertSame("id,import_error\r\nx,bad\r\n", $response->streamedContent());
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('orders-rejected.csv', (string) $response->headers->get('Content-Disposition'));

        $import->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->actingAs($this->user)->get("/api/imports/{$import->id}/rejected")->assertStatus(410);
    }

    public function test_a_file_name_with_path_separators_still_downloads(): void
    {
        $import = $this->import(['status' => ImportStatus::Completed, 'name' => 'a/b\\c%.csv']);
        $import->forceFill(['file_path' => 'f1', 'rejected_path' => 'f1.rejected.csv', 'expires_at' => now()->addHour()])->save();
        Storage::disk('imports')->put('f1.rejected.csv', "id,import_error\r\nx,bad\r\n");

        $response = $this->actingAs($this->user)->get("/api/imports/{$import->id}/rejected")->assertOk();

        $this->assertStringContainsString('a_b_c_-rejected.csv', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_changing_or_deleting_a_connection_cancels_its_imports(): void
    {
        $import = $this->ready();

        $settings = ['name' => 'Renamed', 'type' => 'mysql', 'host' => 'db2.example.test', 'port' => $this->profile->port, 'username' => $this->profile->username];
        $this->actingAs($this->user)->putJson("/api/connections/{$this->profile->id}", $settings)->assertSuccessful();

        $this->assertSame(ImportStatus::Cancelled, $import->refresh()->status);

        $second = $this->ready();
        $this->actingAs($this->user)->deleteJson("/api/connections/{$this->profile->id}")->assertSuccessful();
        $this->assertSame(ImportStatus::Cancelled, $second->refresh()->status);
    }

    public function test_jobs_carry_only_the_id(): void
    {
        $import = $this->ready();
        $this->start($import)->assertOk();

        Queue::assertPushed(RunImport::class, static fn (RunImport $job): bool => ! str_contains(serialize($job), 'secret_marker') && ! str_contains(serialize($job), 'people'));
    }

    public function test_a_guest_and_an_inactive_user_are_refused(): void
    {
        $this->getJson('/api/imports')->assertUnauthorized();
        $inactive = User::factory()->create(['is_active' => false]);
        $this->actingAs($inactive)->getJson('/api/imports')->assertUnauthorized();
        $this->assertInstanceOf(ImportStorage::class, $this->app->make(ImportStorage::class));
    }
}
