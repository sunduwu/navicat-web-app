<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Drivers\Pdo\TlsFiles;
use App\Enums\ExportStatus;
use App\Models\DataExport;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

class ExportPruneTest extends ExportTestCase
{
    private function file(string $path, int $hoursOld = 0): void
    {
        Storage::disk('exports')->put($path, 'x');
        touch(Storage::disk('exports')->path($path), time() - $hoursOld * 3600);
    }

    public function test_expired_files_and_orphans_are_removed(): void
    {
        $expired = $this->export(['status' => ExportStatus::Completed])->forceFill(['file_path' => 'old.csv', 'expires_at' => now()->subMinute()]);
        $kept = $this->export(['status' => ExportStatus::Completed])->forceFill(['file_path' => 'new.csv', 'expires_at' => now()->addMinute()]);
        $expired->save();
        $kept->save();
        $this->file('old.csv', 25);
        $this->file('new.csv', 25);
        $this->file('orphan.csv', 25);
        $this->file('orphan.zip.tmp/1.csv', 25);
        touch(Storage::disk('exports')->path('orphan.zip.tmp'), time() - 25 * 3600);
        $this->file('recent-orphan.part', 1);
        $this->file('.gitignore', 999);
        $outside = dirname(Storage::disk('exports')->path('x')).'/../outside-exports.txt';
        file_put_contents($outside, 'x');
        touch($outside, time() - 999 * 3600);

        $this->assertSame(0, Artisan::call('exports:prune'));

        $this->assertEqualsCanonicalizing(['.gitignore', 'new.csv', 'recent-orphan.part'], $this->files());
        $this->assertDirectoryDoesNotExist(Storage::disk('exports')->path('orphan.zip.tmp'));
        $this->assertSame([ExportStatus::Expired, null], [$expired->refresh()->status, $expired->file_path]);
        $this->assertSame(ExportStatus::Completed, $kept->refresh()->status);
        $this->assertFileExists($outside);
        unlink($outside);
    }

    public function test_an_export_whose_worker_stopped_is_failed(): void
    {
        $this->limits(timeoutSeconds: 600);
        $stalled = $this->running(now()->subSeconds(721), 'a.csv');
        $alive = $this->running(now()->subSeconds(700), 'b.csv');
        $this->file('a.csv.part');
        $this->file('b.csv.part');

        $this->assertSame(0, Artisan::call('exports:prune'));

        $this->assertSame([ExportStatus::Failed, 'worker_stopped'], [$stalled->refresh()->status, $stalled->error_code]);
        $this->assertSame(ExportStatus::Running, $alive->refresh()->status);
        $this->assertSame(['b.csv.part'], $this->files());
    }

    private function running(\DateTimeInterface $heartbeat, string $path): DataExport
    {
        $export = $this->export(['status' => ExportStatus::Running])->forceFill(['heartbeat_at' => $heartbeat, 'file_path' => $path]);
        $export->save();

        return $export;
    }

    public function test_the_prune_is_scheduled(): void
    {
        $commands = array_map(static fn (Event $event): string => (string) $event->command, $this->app->make(Schedule::class)->events());

        $this->assertNotSame([], array_filter($commands, static fn (string $command): bool => str_contains($command, 'exports:prune')));
    }

    public function test_tls_files_left_by_a_crashed_connect_are_removed(): void
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dbstudio_it_tls_'.bin2hex(random_bytes(4));
        mkdir($directory);
        TlsFiles::useDirectory($directory);

        try {
            file_put_contents($directory.'/old.pem', 'x');
            touch($directory.'/old.pem', time() - 600);

            Artisan::call('exports:prune');

            $this->assertFileDoesNotExist($directory.'/old.pem');
        } finally {
            TlsFiles::useDirectory(null);
            @array_map('unlink', glob($directory.'/*') ?: []);
            @rmdir($directory);
        }
    }
}
