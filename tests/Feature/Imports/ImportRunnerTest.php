<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Data\Database\Import\ImportColumn;
use App\Data\Database\Import\ImportTable;
use App\Data\Database\Import\ImportWrite;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\QueryResult;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\TableDefinition;
use App\Data\Import\ColumnMapping;
use App\Data\Import\ImportPlan;
use App\Enums\DuplicateAction;
use App\Enums\ImportFormat;
use App\Enums\ImportStatus;
use App\Enums\ImportValueKind;
use App\Enums\Role;
use App\Exceptions\Database\QueryExecutionException;
use App\Jobs\RunImport;
use App\Models\ConnectionShare;
use App\Models\DataImport;
use App\Models\User;
use App\Services\Import\ImportRunner;
use App\Services\Import\ImportStorage;
use Closure;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\Drivers\FakeDriver;

final class ImportRunnerTest extends ImportTestCase
{
    private float $clock = 1000.0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->when(ImportRunner::class)->needs(Closure::class)->give(fn (): Closure => fn (): float => $this->clock);
        $this->recordAudit();
        FakeDriver::$importTables = ['people' => self::people()];
    }

    private static function people(bool $transactional = true): ImportTable
    {
        return new ImportTable(new TableReference('people', null, 'shop'), [
            new ImportColumn('id', 'int', ImportValueKind::Integer, null, false, true, false),
            new ImportColumn('name', 'varchar(50)', ImportValueKind::Text, null, true, false, false),
            new ImportColumn('born', 'date', ImportValueKind::Date, null, true, false, false),
        ], [['id']], $transactional);
    }

    /**
     * @param  list<string>  $fields  Of the inspection.
     */
    private function queued(string $content, ?ImportPlan $plan = null, ImportFormat $format = ImportFormat::Csv, ?string $table = 'people', array $fields = ['id', 'name']): DataImport
    {
        $plan ??= new ImportPlan(
            mappings: array_map(static fn (string $field): ColumnMapping => new ColumnMapping($field, $field), $fields),
            tableVersion: self::people()->version(),
        );
        $import = $this->import([
            'status' => ImportStatus::Queued,
            'format' => $format,
            'target' => ['database' => 'shop', 'schema' => null, 'table' => $table],
            'file_bytes' => strlen($content),
        ]);
        $import->forceFill([
            'file_path' => 'f'.$import->id,
            'options' => ['plan' => $plan->toArray()],
            'inspection' => ['fields' => array_map(static fn (string $name): array => ['name' => $name], $fields)],
        ])->save();
        Storage::disk('imports')->put('f'.$import->id, $content);

        return $import;
    }

    private function runImport(DataImport $import): DataImport
    {
        $this->app->make(ImportRunner::class)->run($import->id);

        return $import->refresh();
    }

    private function assertEnded(DataImport $import, ImportStatus $status, ?string $code = null): void
    {
        $this->assertSame([$status, $code], [$import->status, $import->error_code], (string) $import->error_message);
        $this->assertNull($import->options);
        $this->assertNull($import->inspection);
        $this->assertNotNull($import->finished_at);
        $this->assertFalse(Storage::disk('imports')->exists('f'.$import->id), 'the uploaded file is gone');
        $this->assertContains(['end', null], FakeDriver::$importLog);
    }

    private static function csv(int $rows, ?Closure $name = null): string
    {
        $content = "id,name\n";

        for ($i = 1; $i <= $rows; $i++) {
            $content .= $i.','.($name === null ? 'n'.$i : $name($i))."\n";
        }

        return $content;
    }

    /**
     * @return list<int>
     */
    private static function batches(): array
    {
        return array_values(array_map(static fn (array $call): int => (int) $call[1], array_filter(FakeDriver::$importLog, static fn (array $call): bool => $call[0] === 'insert')));
    }

    public function test_all_rows_are_written_in_batches(): void
    {
        $content = self::csv(1200);
        $import = $this->runImport($this->queued($content));

        $this->assertEnded($import, ImportStatus::Completed);
        $this->assertSame([500, 500, 200], self::batches());
        $this->assertSame([1200, 1200, 0, 0, 0, strlen($content)], [$import->rows_read, $import->rows_inserted, $import->rows_updated, $import->rows_kept, $import->rows_bad, $import->bytes_read]);
        $this->assertCount(1200, FakeDriver::$importedRows);
        $this->assertSame([1, 'n1'], FakeDriver::$importedRows[0]);
        $this->assertNull($import->rejected_path);

        /** @var ImportWrite $write */
        $write = FakeDriver::$importLog[1][1];
        $this->assertSame(['id', 'name'], $write->columns);
        $this->assertSame(DuplicateAction::Report, $write->duplicates);

        $entry = $this->audited('import.finish');
        $this->assertSame(['completed', 1200, 0, 0, 0, 'csv', 'people'], [$entry['status'], $entry['rows_inserted'], $entry['rows_updated'], $entry['rows_kept'], $entry['rows_bad'], $entry['format'], $entry['table']]);
        $this->assertStringNotContainsString('n1', (string) json_encode($this->audit));
    }

    public function test_a_bad_row_imports_nothing_by_default(): void
    {
        $content = self::csv(5, static fn (int $i): string => 'n'.$i);
        $content = str_replace("3,n3\n", "x3,n3\n", $content);
        $import = $this->runImport($this->queued($content));

        $this->assertEnded($import, ImportStatus::Failed, 'bad_rows');
        $this->assertSame([0, 1, 5], [$import->rows_inserted, $import->rows_bad, $import->rows_read]);
        $this->assertSame([['position' => 4, 'column' => 'id', 'reason' => '“x3” is not a whole number.']], $import->bad_rows);
        $this->assertSame([], FakeDriver::$importedRows);
        $this->assertContains(['rollback', null], FakeDriver::$importLog);
        $this->assertNotContains(['commit', null], FakeDriver::$importLog);
        $this->assertStringContainsString('nothing was imported', (string) $import->error_message);
        $this->assertSame("id,name,import_error\r\nx3,n3,“x3” is not a whole number.\r\n", Storage::disk('imports')->get('f'.$import->id.'.rejected.csv'));
        $this->assertSame('f'.$import->id.'.rejected.csv', $import->rejected_path);
        $this->assertNotNull($import->expires_at);
    }

    public function test_bad_rows_can_be_skipped(): void
    {
        $content = str_replace("3,n3\n", "x3,n3\n", self::csv(5));
        $import = $this->runImport($this->queued($content, new ImportPlan(
            mappings: [new ColumnMapping('id', 'id'), new ColumnMapping('name', 'name')],
            tableVersion: self::people()->version(),
            skipBadRows: true,
        )));

        $this->assertEnded($import, ImportStatus::Completed);
        $this->assertSame([4, 1], [$import->rows_inserted, $import->rows_bad]);
        $this->assertSame([1, 2, 4, 5], array_column(FakeDriver::$importedRows, 0));
        $this->assertTrue(Storage::disk('imports')->exists('f'.$import->id.'.rejected.csv'));
    }

    public function test_a_batch_the_server_rejects_is_written_row_by_row(): void
    {
        FakeDriver::$rowCheck = static fn (array $row): ?string => $row[1] === 'n7' ? 'Duplicate entry for key PRIMARY' : null;
        $import = $this->runImport($this->queued(self::csv(10), new ImportPlan(
            mappings: [new ColumnMapping('id', 'id'), new ColumnMapping('name', 'name')],
            tableVersion: self::people()->version(),
            skipBadRows: true,
        )));

        $this->assertEnded($import, ImportStatus::Completed);
        $this->assertSame([10, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1], self::batches());
        $this->assertSame([9, 1], [$import->rows_inserted, $import->rows_bad]);
        $this->assertSame([['position' => 8, 'column' => null, 'reason' => 'Duplicate entry for key PRIMARY']], $import->bad_rows);
    }

    public function test_the_first_mode_stops_after_100_bad_rows(): void
    {
        $import = $this->runImport($this->queued(self::csv(300, static fn (int $i): string => 'n'.$i), new ImportPlan(
            mappings: [new ColumnMapping('name', 'id')],
            tableVersion: self::people()->version(),
        ), fields: ['id', 'name']));

        $this->assertEnded($import, ImportStatus::Failed, 'bad_rows');
        $this->assertSame([0, 100, 100], [$import->rows_inserted, $import->rows_bad, $import->rows_read]);
        $this->assertCount(100, (array) $import->bad_rows);
        $this->assertStringContainsString('at least 100 rows', (string) $import->error_message);
    }

    public function test_more_bad_rows_than_allowed_fail_the_skip_mode(): void
    {
        $content = str_replace(["2,n2\n", "3,n3\n", "4,n4\n"], ["x,n2\n", "y,n3\n", "z,n4\n"], self::csv(6));
        $import = $this->runImport($this->queued($content, new ImportPlan(
            mappings: [new ColumnMapping('id', 'id')],
            tableVersion: self::people()->version(),
            skipBadRows: true,
            maxBadRows: 2,
        )));

        $this->assertEnded($import, ImportStatus::Failed, 'too_many_bad_rows');
        $this->assertSame([0, 3], [$import->rows_inserted, $import->rows_bad]);
        $this->assertSame([], FakeDriver::$importedRows);
        $this->assertStringContainsString('more than 2', (string) $import->error_message);
    }

    public function test_an_unreadable_record_is_a_bad_row(): void
    {
        $content = "id,name\n1,a\n2,b,extra\n3,c\n";
        $import = $this->runImport($this->queued($content, new ImportPlan(
            mappings: [new ColumnMapping('id', 'id'), new ColumnMapping('name', 'name')],
            tableVersion: self::people()->version(),
            skipBadRows: true,
        )));

        $this->assertEnded($import, ImportStatus::Completed);
        $this->assertSame([2, 1], [$import->rows_inserted, $import->rows_bad]);
        $this->assertSame(3, $import->bad_rows[0]['position'] ?? null);
        $this->assertNull($import->bad_rows[0]['column']);
    }

    public function test_a_lost_connection_fails_the_import_in_skip_mode(): void
    {
        FakeDriver::$rowCheck = static fn (array $row): ?QueryExecutionException => $row[0] === 501 ? new QueryExecutionException('server has gone away') : null;
        $import = $this->runImport($this->queued(self::csv(800), new ImportPlan(
            mappings: [new ColumnMapping('id', 'id')],
            tableVersion: self::people()->version(),
            skipBadRows: true,
        )));

        $this->assertEnded($import, ImportStatus::Failed, 'query_failed');
        $this->assertSame([0, 0], [$import->rows_inserted, $import->rows_bad]);
        $this->assertSame([], FakeDriver::$importedRows);
        $this->assertStringContainsString('server has gone away', (string) $import->error_message);
    }

    public function test_a_failed_commit_reports_no_rows(): void
    {
        FakeDriver::$commitFailure = new QueryExecutionException('commit failed');
        $import = $this->runImport($this->queued(self::csv(3)));

        $this->assertEnded($import, ImportStatus::Failed, 'query_failed');
        $this->assertSame([0, 0, 0], [$import->rows_inserted, $import->rows_updated, $import->rows_kept]);
    }

    public function test_the_rejected_rows_are_saved_before_the_commit(): void
    {
        $saved = null;
        FakeDriver::$onCommit = static function () use (&$saved): void {
            $saved = Storage::disk('imports')->get((string) collect(Storage::disk('imports')->files())->first(static fn (string $file): bool => str_ends_with($file, '.rejected.csv')));
        };
        $import = $this->runImport($this->queued(str_replace("3,n3\n", "x3,n3\n", self::csv(5)), new ImportPlan(
            mappings: [new ColumnMapping('id', 'id'), new ColumnMapping('name', 'name')],
            tableVersion: self::people()->version(),
            skipBadRows: true,
        )));

        $this->assertEnded($import, ImportStatus::Completed);
        // A file that cannot be saved must fail the import before anything is committed.
        $this->assertSame("id,name,import_error\r\nx3,n3,“x3” is not a whole number.\r\n", $saved);
    }

    public function test_a_table_that_cannot_undo_writes_nothing_after_a_bad_row(): void
    {
        FakeDriver::$importTables = ['people' => self::people(transactional: false)];
        $import = $this->runImport($this->queued(str_replace("3,n3\n", "x3,n3\n", self::csv(5)), new ImportPlan(
            mappings: [new ColumnMapping('id', 'id'), new ColumnMapping('name', 'name')],
            tableVersion: self::people(transactional: false)->version(),
        )));

        $this->assertEnded($import, ImportStatus::Failed, 'bad_rows');
        $this->assertSame([], FakeDriver::$importedRows);
        $this->assertSame([0, 1], [$import->rows_inserted, $import->rows_bad]);
        $this->assertStringContainsString('nothing was imported', (string) $import->error_message);
    }

    public function test_a_table_that_cannot_undo_reports_the_rows_that_stay(): void
    {
        FakeDriver::$importTables = ['people' => self::people(transactional: false)];
        FakeDriver::$maxBatchRows = 2;
        $import = $this->runImport($this->queued(str_replace("3,n3\n", "x3,n3\n", self::csv(5)), new ImportPlan(
            mappings: [new ColumnMapping('id', 'id'), new ColumnMapping('name', 'name')],
            tableVersion: self::people(transactional: false)->version(),
        )));

        $this->assertEnded($import, ImportStatus::Failed, 'bad_rows');
        $this->assertSame([[1, 'n1'], [2, 'n2']], FakeDriver::$importedRows, 'rows after the bad one are not written');
        $this->assertSame([2, 1], [$import->rows_inserted, $import->rows_bad]);
        $this->assertStringNotContainsString('nothing was imported', (string) $import->error_message);
        $this->assertStringContainsString('2 rows written before it stay in the table, which cannot undo them', (string) $import->error_message);
    }

    public function test_a_table_that_cannot_undo_keeps_its_count_when_the_server_fails(): void
    {
        FakeDriver::$importTables = ['people' => self::people(transactional: false)];
        FakeDriver::$maxBatchRows = 2;
        FakeDriver::$rowCheck = static fn (array $row): ?QueryExecutionException => $row[0] === 3 ? new QueryExecutionException('server has gone away') : null;
        $import = $this->runImport($this->queued(self::csv(5), new ImportPlan(
            mappings: [new ColumnMapping('id', 'id'), new ColumnMapping('name', 'name')],
            tableVersion: self::people(transactional: false)->version(),
        )));

        $this->assertEnded($import, ImportStatus::Failed, 'query_failed');
        $this->assertSame(2, $import->rows_inserted);
        $this->assertCount(2, FakeDriver::$importedRows);
        $this->assertStringContainsString('2 rows written before it stay in the table, which cannot undo them', (string) $import->error_message);
    }

    public function test_duplicates_are_counted(): void
    {
        FakeDriver::$rowOutcome = static fn (array $row): string => $row[0] % 2 === 0 ? 'updated' : 'inserted';
        $import = $this->runImport($this->queued(self::csv(5), new ImportPlan(
            mappings: [new ColumnMapping('id', 'id'), new ColumnMapping('name', 'name')],
            tableVersion: self::people()->version(),
            duplicates: DuplicateAction::Update,
            key: ['id'],
        )));

        $this->assertEnded($import, ImportStatus::Completed);
        $this->assertSame([3, 2], [$import->rows_inserted, $import->rows_updated]);
        $this->assertSame(['id'], FakeDriver::$importLog[1][1]->key);
    }

    public function test_a_changed_table_fails_before_writing(): void
    {
        $import = $this->queued(self::csv(2));
        FakeDriver::$importTables = ['people' => self::people(transactional: false)];
        $import = $this->runImport($import);

        $this->assertSame([ImportStatus::Failed, 'table_changed'], [$import->status, $import->error_code]);
        $this->assertSame([], self::batches());
    }

    public function test_a_missing_table_fails(): void
    {
        $import = $this->queued(self::csv(2));
        FakeDriver::$importTables = [];

        $this->assertSame('table_not_found', $this->runImport($import)->error_code);
    }

    public function test_revoked_access_fails_before_connecting(): void
    {
        $import = $this->queued(self::csv(2));
        $this->user->forceFill(['role' => Role::ReadOnly])->save();

        $import = $this->runImport($import);

        $this->assertSame([ImportStatus::Failed, 'access_revoked'], [$import->status, $import->error_code]);
        $this->assertSame([], FakeDriver::$log);
        $this->assertFalse(Storage::disk('imports')->exists('f'.$import->id));
    }

    public function test_a_read_share_cannot_import_and_a_write_share_can(): void
    {
        $owner = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->profile->forceFill(['user_id' => $owner->id])->save();
        ConnectionShare::query()->insert(['connection_profile_id' => $this->profile->id, 'user_id' => $this->user->id, 'access' => 'read', 'created_at' => now(), 'updated_at' => now()]);

        $import = $this->runImport($this->queued(self::csv(2)));

        $this->assertSame([ImportStatus::Failed, 'access_revoked'], [$import->status, $import->error_code]);
        $this->assertSame([], FakeDriver::$log);

        ConnectionShare::query()->update(['access' => 'write']);
        $this->assertSame(ImportStatus::Completed, $this->runImport($this->queued(self::csv(2)))->status);
    }

    public function test_a_deactivated_user_cannot_import(): void
    {
        $import = $this->queued(self::csv(2));
        $this->user->forceFill(['is_active' => false])->save();

        $this->assertSame('access_revoked', $this->runImport($import)->error_code);
    }

    public function test_a_deleted_connection_fails_the_import(): void
    {
        $import = $this->queued(self::csv(2));
        $this->profile->delete();

        $this->assertSame('access_revoked', $this->runImport($import)->error_code);
    }

    public function test_a_second_delivery_does_nothing(): void
    {
        $import = $this->queued(self::csv(2));
        $this->runImport($import);
        $log = FakeDriver::$importLog;

        $this->app->make(ImportRunner::class)->run($import->id);

        $this->assertSame($log, FakeDriver::$importLog);
    }

    public function test_cancelling_between_batches_rolls_back(): void
    {
        FakeDriver::$maxBatchRows = 2;
        $import = $this->queued(self::csv(10));
        FakeDriver::$rowCheck = static function (array $row) use ($import): ?string {
            if ($row[0] === 3) {
                DataImport::query()->whereKey($import->id)->update(['cancel_requested' => true]);
            }

            return null;
        };

        $import = $this->runImport($import);

        $this->assertEnded($import, ImportStatus::Cancelled);
        $this->assertSame([2, 2], self::batches());
        $this->assertSame([], FakeDriver::$importedRows);
        $this->assertSame(0, $import->rows_inserted);
    }

    public function test_the_time_limit_ends_the_import(): void
    {
        $this->importLimits(timeoutSeconds: 60);
        FakeDriver::$maxBatchRows = 2;
        FakeDriver::$rowCheck = function (array $row): ?string {
            $this->clock += 40;

            return null;
        };

        $import = $this->runImport($this->queued(self::csv(10)));

        $this->assertEnded($import, ImportStatus::Failed, 'time_limit');
        $this->assertSame(0, $import->rows_inserted);
        $this->assertSame(60, FakeDriver::$importLog[1][1]->timeoutSeconds);
    }

    public function test_a_field_first_seen_after_the_inspected_rows_is_named_in_a_warning(): void
    {
        $content = '[{"id": 1, "name": "a"}, {"id": 2, "name": "b", "extra": 5}, {"id": 3}]';
        $import = $this->runImport($this->queued($content, format: ImportFormat::Json));

        $this->assertEnded($import, ImportStatus::Completed);
        $this->assertSame([[1, 'a'], [2, 'b'], [3, 'DEFAULT']], FakeDriver::$importedRows);
        $this->assertSame(['1 record has a field that was not in the inspected rows, and was not imported: “extra”.'], $import->warnings);
    }

    public function test_a_new_table_is_created_and_kept(): void
    {
        FakeDriver::$plan = new SchemaChangePlan(['CREATE TABLE fresh'], [], true);
        FakeDriver::$importTablesAfterApply = ['fresh' => self::fresh()];
        $import = $this->runImport($this->queued(self::csv(2), self::freshPlan(), table: null));

        $this->assertEnded($import, ImportStatus::Completed);
        $this->assertSame(['CREATE TABLE fresh'], FakeDriver::$appliedPlans[0]->statements);
        $this->assertCount(1, FakeDriver::$appliedPlans);
        $this->assertSame(2, $import->rows_inserted);
        $this->assertSame('fresh', $import->target['table']);
        $this->assertSame('create', $this->audited('schema.change')['action']);
    }

    public function test_a_new_table_is_dropped_when_nothing_was_imported(): void
    {
        FakeDriver::$plan = new SchemaChangePlan(['CREATE TABLE fresh'], [], true);
        FakeDriver::$importTablesAfterApply = ['fresh' => self::fresh()];
        FakeDriver::$definitionsAfterApply = ['fresh' => self::freshDefinition()];
        $import = $this->runImport($this->queued("id,name\nx,a\n", self::freshPlan(), table: null));

        $this->assertSame('bad_rows', $import->error_code);
        $this->assertSame(['DROP fresh'], FakeDriver::$appliedPlans[1]->statements ?? null);
        $this->assertStringContainsString('was removed', (string) $import->error_message);
    }

    public function test_a_new_table_that_someone_else_filled_is_left_alone(): void
    {
        FakeDriver::$plan = new SchemaChangePlan(['CREATE TABLE fresh'], [], true);
        FakeDriver::$importTablesAfterApply = ['fresh' => self::fresh()];
        FakeDriver::$tableData = new QueryResult([], [[9]], 0.0);
        FakeDriver::$definitionsAfterApply = ['fresh' => self::freshDefinition()];
        $import = $this->runImport($this->queued("id,name\nx,a\n", self::freshPlan(), table: null));

        $this->assertSame('bad_rows', $import->error_code);
        $this->assertCount(1, FakeDriver::$appliedPlans);
    }

    public function test_a_new_table_whose_plan_changed_is_not_created(): void
    {
        FakeDriver::$plan = new SchemaChangePlan(['CREATE TABLE other'], [], true);
        $import = $this->runImport($this->queued(self::csv(2), self::freshPlan(), table: null));

        $this->assertSame([ImportStatus::Failed, 'preview_mismatch'], [$import->status, $import->error_code]);
        $this->assertSame([], FakeDriver::$appliedPlans);
    }

    public function test_a_stalled_import_is_failed_by_the_next_job(): void
    {
        $stalled = $this->import(['status' => ImportStatus::Running]);
        $stalled->forceFill(['heartbeat_at' => now()->subHours(3), 'file_path' => 'old'])->save();

        (new RunImport($this->queued(self::csv(1))->id))->handle($this->app->make(ImportRunner::class), $this->app->make(ImportStorage::class));

        $this->assertSame('worker_stopped', $stalled->refresh()->error_code);
    }

    private static function fresh(): ImportTable
    {
        return new ImportTable(new TableReference('fresh', null, 'shop'), [
            new ImportColumn('id', 'bigint', ImportValueKind::Integer, null, true, false, false),
            new ImportColumn('name', 'text', ImportValueKind::Text, null, true, false, false),
        ], [], true);
    }

    private static function freshDefinition(): TableDefinition
    {
        return TableDefinition::fromArray((array) (self::freshPlan()->newTable['definition'] ?? []), new TableReference('fresh', null, 'shop'));
    }

    private static function freshPlan(): ImportPlan
    {
        return new ImportPlan(
            mappings: [new ColumnMapping('id', 'id'), new ColumnMapping('name', 'name')],
            newTable: [
                'definition' => ['name' => 'fresh', 'columns' => [['name' => 'id', 'type' => 'bigint', 'default' => ['kind' => 'none']], ['name' => 'name', 'type' => 'text', 'default' => ['kind' => 'none']]]],
                'planHash' => (new SchemaChangePlan(['CREATE TABLE fresh'], [], true))->hash(),
            ],
        );
    }
}
