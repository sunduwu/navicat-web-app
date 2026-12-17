<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Enums\ImportStatus;
use App\Exceptions\Import\ImportFailedException;
use App\Exceptions\Import\ImportRejectedException;
use App\Models\DataImport;
use App\Services\Import\ImportStorage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

class ImportStorageTest extends ImportTestCase
{
    private function storage(): ImportStorage
    {
        return $this->app->make(ImportStorage::class);
    }

    private function begun(int $bytes = 5): DataImport
    {
        $import = $this->import(['status' => ImportStatus::Uploading, 'file_bytes' => $bytes]);
        $this->storage()->begin($import);

        return $import;
    }

    private function rejection(callable $action): string
    {
        try {
            $action();
        } catch (ImportRejectedException|ImportFailedException $exception) {
            return $exception->errorCode;
        }

        return 'accepted';
    }

    public function test_pieces_are_appended_in_order_and_repeats_are_ignored(): void
    {
        $import = $this->begun();

        $this->assertSame(3, $this->storage()->append($import, 0, 'abc'));
        $this->assertSame(3, $this->storage()->append($import, 0, 'abc'));
        $this->assertSame(5, $this->storage()->append($import, 3, 'de'));
        $this->assertSame(5, $this->storage()->append($import, 0, 'abc'));
        $this->assertSame('abcde', file_get_contents($this->storage()->path($import)));
        $this->assertSame(5, $import->refresh()->received_bytes);
    }

    public function test_a_gap_or_an_overlap_is_refused(): void
    {
        $import = $this->begun();
        $this->storage()->append($import, 0, 'abc');

        $this->assertSame('upload_offset', $this->rejection(fn () => $this->storage()->append($import, 4, 'x')));
        $this->assertSame('upload_offset', $this->rejection(fn () => $this->storage()->append($import, 2, 'cde')));
        $this->assertSame('abc', file_get_contents($this->storage()->path($import)));
    }

    public function test_more_bytes_than_announced_are_refused(): void
    {
        $import = $this->begun(3);

        $this->assertSame('upload_too_long', $this->rejection(fn () => $this->storage()->append($import, 0, 'abcd')));
        $this->assertSame('', file_get_contents($this->storage()->path($import)));
    }

    public function test_a_full_disk_refuses_the_upload(): void
    {
        $this->importLimits(minFreeBytes: PHP_INT_MAX);
        $import = $this->import(['status' => ImportStatus::Uploading, 'file_bytes' => 3]);

        $this->assertSame('disk_full', $this->rejection(fn () => $this->storage()->begin($import)));
    }

    public function test_discard_keeps_the_rejected_rows(): void
    {
        $import = $this->begun();
        $storage = $this->storage();
        file_put_contents($storage->rejectedPath($import), 'x');
        file_put_contents($storage->tempDirectory($import).'/t', 'x');

        $storage->discard($import);
        $this->assertSame([basename($storage->rejectedPath($import))], $this->importFiles());

        $storage->discardAll($import);
        $this->assertSame([], $this->importFiles());
    }

    public function test_prune_removes_what_is_no_longer_needed(): void
    {
        $storage = $this->storage();
        $old = $this->begun();
        $old->forceFill(['updated_at' => now()->subHours(25)])->save();
        $new = $this->begun();
        $running = $this->begun();
        $running->forceFill(['status' => ImportStatus::Running, 'heartbeat_at' => now(), 'updated_at' => now()->subHours(25)])->save();
        $done = $this->begun();
        file_put_contents($storage->rejectedPath($done), 'x');
        $storage->discard($done);
        $done->forceFill(['status' => ImportStatus::Completed, 'rejected_path' => basename($storage->rejectedPath($done)), 'expires_at' => now()->subMinute()])->save();
        Storage::disk('imports')->put('orphan', 'x');

        foreach ($this->importFiles() as $file) {
            touch(Storage::disk('imports')->path($file), time() - 25 * 3600);
        }

        $this->assertSame(0, Artisan::call('exports:prune'));

        $this->assertEqualsCanonicalizing([basename($storage->path($new)), basename($storage->path($running))], $this->importFiles());
        $this->assertSame([ImportStatus::Cancelled, 'abandoned'], [$old->refresh()->status, $old->error_code]);
        $this->assertNull($done->refresh()->rejected_path);
        $this->assertSame(ImportStatus::Running, $running->refresh()->status);
    }

    public function test_a_stalled_import_is_failed(): void
    {
        $this->importLimits(timeoutSeconds: 600);
        $stalled = $this->begun();
        $stalled->forceFill(['status' => ImportStatus::Running, 'heartbeat_at' => now()->subSeconds(721)])->save();
        $inspecting = $this->begun();
        $inspecting->forceFill(['status' => ImportStatus::Inspecting, 'started_at' => now()->subSeconds(721), 'heartbeat_at' => now()->subSeconds(721)])->save();
        $waiting = $this->begun();
        $waiting->forceFill(['status' => ImportStatus::Inspecting, 'heartbeat_at' => null])->save();

        $this->assertSame(2, $this->storage()->failStalled());

        $this->assertSame([ImportStatus::Failed, 'worker_stopped'], [$stalled->refresh()->status, $stalled->error_code]);
        $this->assertSame(ImportStatus::Failed, $inspecting->refresh()->status);
        $this->assertSame(ImportStatus::Inspecting, $waiting->refresh()->status);
        $this->assertSame([basename($this->storage()->path($waiting))], $this->importFiles());
    }
}
