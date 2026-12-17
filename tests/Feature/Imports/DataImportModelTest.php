<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Enums\ImportStatus;
use App\Models\DataImport;
use Illuminate\Support\Facades\DB;

class DataImportModelTest extends ImportTestCase
{
    public function test_content_is_encrypted_at_rest(): void
    {
        $import = $this->import(['status' => ImportStatus::Running]);
        $import->forceFill([
            'options' => ['nullText' => 'secret_marker'],
            'inspection' => ['rows' => [['secret_marker']]],
            'bad_rows' => [['position' => 1, 'column' => null, 'reason' => 'secret_marker']],
            'target' => ['database' => 'secret_marker', 'schema' => null, 'table' => 'x'],
        ])->save();
        $this->assertSame([['secret_marker']], $import->fresh()?->inspection['rows'] ?? null);
        $this->assertStringNotContainsString('secret_marker', (string) json_encode(DB::table('data_imports')->where('id', $import->id)->first()));

        $import->finish(ImportStatus::Failed, 'bad_rows', "Duplicate entry 'secret_marker'");

        $this->assertSame("Duplicate entry 'secret_marker'", $import->error_message);
        $this->assertStringNotContainsString('secret_marker', (string) json_encode(DB::table('data_imports')->where('id', $import->id)->first()));
    }

    public function test_finishing_clears_options_inspection_and_session(): void
    {
        $import = $this->import(['status' => ImportStatus::Running]);
        $import->forceFill(['options' => ['a' => 1], 'inspection' => ['b' => 2], 'session_id' => '42'])->save();

        $this->assertTrue($import->finish(ImportStatus::Completed));

        $this->assertSame(ImportStatus::Completed, $import->status);
        $this->assertNotNull($import->finished_at);
        $this->assertNull($import->options);
        $this->assertNull($import->inspection);
        $this->assertNull($import->session_id);
    }

    public function test_it_ends_only_once(): void
    {
        $import = $this->import(['status' => ImportStatus::Running]);

        $this->assertTrue($import->finish(ImportStatus::Cancelled));
        $this->assertFalse($import->finish(ImportStatus::Completed));
        $this->assertSame(ImportStatus::Cancelled, $import->status);
    }

    public function test_it_ends_only_from_the_expected_status(): void
    {
        $import = $this->import(['status' => ImportStatus::Ready]);

        $this->assertFalse($import->finish(ImportStatus::Completed, from: ImportStatus::Running));
        $this->assertSame(ImportStatus::Ready, $import->status);
    }

    public function test_private_fields_are_not_serialized(): void
    {
        $array = $this->import()->refresh()->toArray();

        foreach (['options', 'inspection', 'session_id', 'file_path', 'rejected_path'] as $key) {
            $this->assertArrayNotHasKey($key, $array);
        }
    }

    public function test_unfinished_scope(): void
    {
        foreach (ImportStatus::cases() as $status) {
            $this->import(['status' => $status]);
        }

        $this->assertEqualsCanonicalizing(
            [ImportStatus::Uploading, ImportStatus::Inspecting, ImportStatus::Ready, ImportStatus::Queued, ImportStatus::Running],
            DataImport::query()->unfinished()->get()->map(static fn (DataImport $import): ImportStatus => $import->status)->all(),
        );
    }

    public function test_queue_retry_outlasts_both_time_limits(): void
    {
        foreach (['exports', 'imports'] as $kind) {
            $this->assertGreaterThan((int) config("database-connections.$kind.timeout_seconds"), (int) config('queue.connections.exports.retry_after'));
        }
    }

    public function test_the_disk_is_private(): void
    {
        $disk = (array) (require config_path('filesystems.php'))['disks']['imports'];

        $this->assertSame(storage_path('app/imports'), $disk['root'] ?? null);
        $this->assertArrayNotHasKey('url', $disk);
        $this->assertNotTrue($disk['serve'] ?? false);
    }
}
