<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Enums\ExportStatus;
use App\Models\DataExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DataExportModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_source_and_options_are_encrypted_at_rest(): void
    {
        $export = DataExport::factory()->create(['source' => ['sql' => 'SELECT secret_marker'], 'options' => ['nullText' => 'option_marker']]);

        $row = (array) DB::table('data_exports')->where('id', $export->id)->first();
        $this->assertStringNotContainsString('secret_marker', (string) $row['source']);
        $this->assertStringNotContainsString('option_marker', (string) $row['options']);
        $this->assertSame(['sql' => 'SELECT secret_marker'], $export->fresh()?->source);
    }

    public function test_finishing_clears_source_options_and_session(): void
    {
        $export = DataExport::factory()->create(['status' => ExportStatus::Running, 'session_id' => '42']);

        $export->finish(ExportStatus::Failed, 'query_failed', 'No such table.');
        $export->refresh();

        $this->assertSame(ExportStatus::Failed, $export->status);
        $this->assertSame('query_failed', $export->error_code);
        $this->assertSame('No such table.', $export->error_message);
        $this->assertNotNull($export->finished_at);
        $this->assertNull($export->source);
        $this->assertNull($export->options);
        $this->assertNull($export->session_id);
    }

    public function test_private_fields_are_not_serialized(): void
    {
        $array = DataExport::factory()->create(['file_path' => 'x/y.csv'])->refresh()->toArray();

        foreach (['source', 'options', 'session_id', 'file_path'] as $key) {
            $this->assertArrayNotHasKey($key, $array);
        }
    }

    public function test_pending_scope_holds_queued_and_running_exports(): void
    {
        foreach (ExportStatus::cases() as $status) {
            DataExport::factory()->create(['status' => $status]);
        }

        $this->assertEqualsCanonicalizing(
            [ExportStatus::Queued, ExportStatus::Running],
            DataExport::query()->pending()->get()->map(static fn (DataExport $export): ExportStatus => $export->status)->all(),
        );
    }

    public function test_queue_retry_outlasts_the_time_limit(): void
    {
        $this->assertGreaterThan(
            (int) config('database-connections.exports.timeout_seconds'),
            (int) config('queue.connections.exports.retry_after'),
        );
        $this->assertSame('exports', config('queue.connections.exports.queue'));
    }

    public function test_exports_disk_is_private(): void
    {
        $disk = (array) config('filesystems.disks.exports');

        $this->assertSame(storage_path('app/exports'), $disk['root'] ?? null);
        $this->assertArrayNotHasKey('url', $disk);
        $this->assertNotTrue($disk['serve'] ?? false);
    }
}
