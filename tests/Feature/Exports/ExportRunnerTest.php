<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\TableDataRequest;
use App\Enums\ExportFormat;
use App\Enums\ExportSourceKind;
use App\Enums\ExportStatus;
use App\Enums\FilterOperator;
use App\Enums\Role;
use App\Enums\SortDirection;
use App\Exceptions\Database\QueryExecutionException;
use App\Jobs\RunExport;
use App\Models\DataExport;
use App\Models\User;
use App\Services\Export\ExportRunner;
use Closure;
use Generator;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Tests\Fixtures\Drivers\FakeDriver;
use ZipArchive;

class ExportRunnerTest extends ExportTestCase
{
    private float $clock = 1000.0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->when(ExportRunner::class)->needs(Closure::class)->give(fn (): Closure => fn (): float => $this->clock);
    }

    private function revokedShare(): void
    {
        $owner = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->profile->forceFill(['user_id' => $owner->id])->save();
        // No share row for $this->user: the export's connection is someone else's now.
    }

    private function runExport(DataExport $export): DataExport
    {
        $this->app->make(ExportRunner::class)->run($export->id);

        return $export->refresh();
    }

    private function assertEnded(DataExport $export, ExportStatus $status, ?string $code = null): void
    {
        $this->assertSame([$status, $code], [$export->status, $export->error_code], (string) $export->error_message);
        $this->assertNull($export->source);
        $this->assertNull($export->options);
        $this->assertNotNull($export->finished_at);

        if ($status !== ExportStatus::Completed) {
            $this->assertSame([], $this->files());
        }
    }

    public function test_a_table_is_exported(): void
    {
        $this->freezeSecond();
        FakeDriver::$exportStreams['orders'] = [[1], [2], [null]];
        $export = $this->runExport($this->export(['options' => ['nullText' => '-']]));

        $this->assertEnded($export, ExportStatus::Completed);
        $this->assertSame([3, 1, strlen("id\r\n1\r\n2\r\n-\r\n")], [$export->rows_written, $export->tables_done, $export->bytes_written]);
        $this->assertTrue($export->expires_at?->equalTo(now()->addHours(24)));
        $this->assertSame([$export->file_path], $this->files());
        $this->assertStringNotContainsString('orders', (string) $export->file_path);
        $this->assertSame("id\r\n1\r\n2\r\n-\r\n", Storage::disk('exports')->get((string) $export->file_path));
        $this->assertSame('end', FakeDriver::$exportLog[count(FakeDriver::$exportLog) - 1][0]);
    }

    public function test_the_request_reaches_the_driver(): void
    {
        $this->runExport($this->export([
            'source_kind' => ExportSourceKind::Rows,
            'source' => [
                'database' => 'shop', 'schema' => null, 'tables' => ['orders'], 'columns' => ['id', 'note'],
                'sort' => [['column' => 'id', 'direction' => 'desc']], 'search' => ' x ',
                'filter' => ['matchAll' => false, 'conditions' => [['column' => 'note', 'operator' => 'contains', 'value' => '']]],
                'keys' => [['id' => 7], ['id' => 'a']],
            ],
        ]));

        /** @var array{TableReference, TableDataRequest, list<array<string, scalar>>} $call */
        $call = FakeDriver::$exportLog[1][1];
        [$table, $request, $keys] = $call;
        $this->assertSame(['orders', null, 'shop'], [$table->name, $table->schema, $table->database]);
        $this->assertSame(['id', 'note'], $request->columns);
        $this->assertSame(['id', SortDirection::Descending], [$request->orderBy[0]->column, $request->orderBy[0]->direction]);
        $this->assertSame([false, FilterOperator::Contains, ''], [$request->filter?->matchAll, $request->filter?->conditions[0]->operator, $request->filter?->conditions[0]->value]);
        $this->assertSame(' x ', $request->search);
        $this->assertSame([['id' => 7], ['id' => 'a']], $keys);
    }

    public function test_a_second_delivery_does_nothing(): void
    {
        $export = $this->runExport($this->export());
        $calls = count(FakeDriver::$exportLog);
        $path = $export->file_path;
        $this->assertSame($path, $this->runExport($export)->file_path);
        $this->assertCount($calls, FakeDriver::$exportLog);
        $this->app->make(ExportRunner::class)->run('00000000-0000-0000-0000-000000000000');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function revocations(): array
    {
        return ['inactive user' => ['inactive'], 'role' => ['role'], 'deleted profile' => ['profile'], 'query permission' => ['query'], 'other owner' => ['owner'], 'share revoked' => ['share']];
    }

    #[DataProvider('revocations')]
    public function test_access_is_checked_again_before_connecting(string $change): void
    {
        $export = $this->export($change === 'query' ? ['source_kind' => ExportSourceKind::Query, 'source' => ['database' => null, 'sql' => 'SELECT 1']] : []);
        match ($change) {
            'inactive' => $this->user->forceFill(['is_active' => false])->save(),
            'role' => $this->user->forceFill(['role' => Role::ReadOnly])->save(),
            'profile' => $this->profile->delete(),
            'query' => Gate::before(static fn (User $user, string $ability): ?bool => $ability === 'sql.execute' ? false : null),
            // Phase 9A: the export was started through a share that is then removed.
            'share' => $this->revokedShare(),
            default => $this->profile->forceFill(['user_id' => User::factory()->create()->id])->save(),
        };

        $this->assertEnded($this->runExport($export), ExportStatus::Failed, 'access_revoked');
        $this->assertSame([], FakeDriver::$log);
    }

    public function test_a_failure_while_reading_leaves_no_file(): void
    {
        $password = 'S3cret-in-message';
        $this->profile->setPassword($password);
        $this->profile->save();
        FakeDriver::$exportStreams['orders'] = static function () use ($password): Generator {
            yield [1];
            yield [2];
            yield [3];

            throw new QueryExecutionException('Lost it with '.$password);
        };
        $export = $this->runExport($this->export());

        $this->assertEnded($export, ExportStatus::Failed, (new QueryExecutionException(''))->errorCode());
        $this->assertSame('Lost it with [redacted]', $export->error_message);
    }

    public function test_an_unexpected_error_is_not_shown(): void
    {
        FakeDriver::$exportStreams['orders'] = new RuntimeException('internal /var/www detail');
        $export = $this->runExport($this->export());

        $this->assertEnded($export, ExportStatus::Failed, 'unexpected_error');
        $this->assertSame('The export failed unexpectedly.', $export->error_message);
    }

    public function test_a_cancelled_export_stops_and_leaves_no_file(): void
    {
        $export = $this->export();
        $wentOn = false;
        FakeDriver::$exportStreams['orders'] = function () use ($export, &$wentOn): Generator {
            yield [1];
            DB::table('data_exports')->where('id', $export->id)->update(['cancel_requested' => true]);
            $this->clock += 2;
            yield [2];
            $wentOn = true;
        };

        $this->assertEnded($this->runExport($export), ExportStatus::Cancelled);
        $this->assertFalse($wentOn);
    }

    public function test_an_interrupted_statement_counts_as_cancelled(): void
    {
        $export = $this->export();
        FakeDriver::$exportStreams['orders'] = static function () use ($export): Generator {
            yield from [];
            DB::table('data_exports')->where('id', $export->id)->update(['cancel_requested' => true]);

            throw new QueryExecutionException('Query execution was interrupted');
        };

        $this->assertEnded($this->runExport($export), ExportStatus::Cancelled);
    }

    public function test_an_export_ended_by_someone_else_keeps_its_status(): void
    {
        $export = $this->export();
        FakeDriver::$exportStreams['orders'] = static function () use ($export): Generator {
            yield [1];
            $export->refresh()->finish(ExportStatus::Failed, 'worker_stopped', 'Stopped.');
        };

        $this->assertEnded($this->runExport($export), ExportStatus::Failed, 'worker_stopped');
    }

    public function test_progress_is_saved_while_rows_flow(): void
    {
        $export = $this->export();
        $seen = null;
        FakeDriver::$exportStreams['orders'] = function () use ($export, &$seen): Generator {
            yield [1];
            $this->travel(5)->seconds();
            $this->clock += 5;
            yield [2];
            $export->refresh();
            $seen = [$export->status, $export->rows_written, $export->silentSeconds() < 2];
        };

        $this->assertEnded($this->runExport($export), ExportStatus::Completed);
        $this->assertSame([ExportStatus::Running, 2, true], $seen);
    }

    public function test_limits_end_the_export(): void
    {
        $this->limits(maxFileBytes: 10);
        FakeDriver::$exportStreams['orders'] = [[1], [2], [3], [4], [5]];
        $this->assertEnded($this->runExport($this->export()), ExportStatus::Failed, 'file_too_large');

        $this->limits(timeoutSeconds: 60);
        FakeDriver::$exportStreams['orders'] = function (): Generator {
            yield [1];
            $this->clock += 61;
            yield [2];
        };
        $this->assertEnded($this->runExport($this->export()), ExportStatus::Failed, 'time_limit');

        $this->limits(minFreeBytes: PHP_INT_MAX);
        $this->assertEnded($this->runExport($this->export()), ExportStatus::Failed, 'disk_full');
    }

    #[RequiresPhpExtension('zip')]
    public function test_several_tables_become_one_zip(): void
    {
        FakeDriver::$exportStreams = ['a/b' => [[1]], 'a_b' => [[2], [3]]];
        $export = $this->runExport($this->export([
            'source_kind' => ExportSourceKind::Tables, 'tables_total' => 2,
            'source' => ['database' => 'shop', 'schema' => null, 'tables' => ['a/b', 'a_b']],
        ]));

        $this->assertEnded($export, ExportStatus::Completed);
        $this->assertSame([3, 2], [$export->rows_written, $export->tables_done]);
        $this->assertSame([$export->file_path], $this->files());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('exports')->path((string) $export->file_path)));
        $this->assertSame(2, $zip->numFiles);
        $this->assertSame("id\r\n1\r\n", $zip->getFromName('a_b.csv'));
        $this->assertSame("id\r\n2\r\n3\r\n", $zip->getFromName('a_b (2).csv'));
        $zip->close();
    }

    public function test_several_tables_become_one_sql_file(): void
    {
        FakeDriver::$exportStreams = ['a' => [[1]], 'b' => [[2]]];
        $export = $this->runExport($this->export([
            'source_kind' => ExportSourceKind::Tables, 'tables_total' => 2, 'format' => ExportFormat::Sql,
            'source' => ['database' => 'shop', 'schema' => null, 'tables' => ['a', 'b']],
        ]));

        $this->assertEnded($export, ExportStatus::Completed);
        $sql = (string) Storage::disk('exports')->get((string) $export->file_path);
        $this->assertMatchesRegularExpression('/SET header;\nCREATE TABLE a;\nCREATE TABLE b;\nINSERT INTO "a" \("id"\) VALUES\n\(1\);\nINSERT INTO "b" .*\n\(2\);\nSET footer;\n$/', $sql);
        $this->assertSame(['A trigger is missing.', 'A trigger is missing.'], $export->warnings);
    }

    public function test_what_the_snapshot_cannot_promise_is_a_warning(): void
    {
        FakeDriver::$exportStreams = ['orders' => [[1]]];
        FakeDriver::$exportWarnings = ['The rows are read as they are committed.'];
        $export = $this->runExport($this->export());

        $this->assertEnded($export, ExportStatus::Completed);
        $this->assertSame(['The rows are read as they are committed.'], $export->warnings);
    }

    public function test_a_query_is_exported_as_inserts(): void
    {
        FakeDriver::$exportStreams['SELECT 1'] = [[1]];
        $export = $this->runExport($this->export([
            'source_kind' => ExportSourceKind::Query, 'format' => ExportFormat::Sql,
            'source' => ['database' => 'shop', 'sql' => 'SELECT 1'], 'options' => ['targetTable' => 'copy'],
        ]));

        $this->assertEnded($export, ExportStatus::Completed);
        $this->assertStringContainsString("SET header;\nINSERT INTO \"copy\" (\"id\") VALUES\n(1);\nSET footer;\n", (string) Storage::disk('exports')->get((string) $export->file_path));
        $this->assertSame('shop', FakeDriver::$lastConfig?->database);
    }

    #[RequiresPhpExtension('zip')]
    public function test_a_spreadsheet_without_the_zip_extension_fails_clearly(): void
    {
        $this->assertEnded($this->runExport($this->export(['format' => ExportFormat::Xlsx])), ExportStatus::Completed);

        Storage::fake('exports');
        $this->extensions(['pdo_mysql']);
        $this->assertEnded($this->runExport($this->export(['format' => ExportFormat::Xlsx])), ExportStatus::Failed, 'extension_missing');
    }

    public function test_the_job_marks_an_export_failed_when_the_queue_gives_up(): void
    {
        $export = $this->export(['status' => ExportStatus::Running]);
        (new RunExport($export->id))->failed(new MaxAttemptsExceededException('x'));

        $this->assertEnded($export->refresh(), ExportStatus::Failed, 'worker_stopped');
    }

    public function test_the_job_runs_the_export(): void
    {
        $export = $this->export();
        RunExport::dispatchSync($export->id);

        $this->assertEnded($export->refresh(), ExportStatus::Completed);
        $job = new RunExport($export->id);
        $this->assertSame([1, 'exports', 'exports'], [$job->tries, $job->connection, $job->queue]);
    }
}
