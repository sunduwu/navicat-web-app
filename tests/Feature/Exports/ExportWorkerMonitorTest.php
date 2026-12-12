<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Enums\ExportStatus;
use App\Services\Export\ExportWorkerMonitor;
use Illuminate\Queue\Events\JobPopping;

class ExportWorkerMonitorTest extends ExportTestCase
{
    /**
     * @return array{status: string, extensions: list<string>}
     */
    private function state(): array
    {
        return $this->app->make(ExportWorkerMonitor::class)->state();
    }

    public function test_a_worker_is_seen_when_it_looks_for_exports(): void
    {
        $this->extensions(['pdo_mysql', 'zip', 'unrelated']);
        $this->assertSame(['status' => 'offline', 'extensions' => []], $this->state());

        event(new JobPopping('database'));
        $this->assertSame('offline', $this->state()['status']);

        event(new JobPopping('exports'));
        $this->assertSame(['status' => 'online', 'extensions' => ['pdo_mysql', 'zip']], $this->state());

        $this->travel(21)->seconds();
        $this->assertSame('offline', $this->state()['status']);
    }

    public function test_a_worker_with_a_running_export_is_busy(): void
    {
        event(new JobPopping('exports'));
        $this->travel(60)->seconds();
        $this->export(['status' => ExportStatus::Running])->forceFill(['heartbeat_at' => now()->subSeconds(30)])->save();
        $this->assertSame('busy', $this->state()['status']);

        $this->travel(2)->minutes();
        $this->assertSame('offline', $this->state()['status']);
    }
}
