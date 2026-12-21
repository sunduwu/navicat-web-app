<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Services\Audit\AuditLogger;
use Illuminate\Console\Command;

class PruneAuditLog extends Command
{
    protected $signature = 'audit:prune';

    protected $description = 'Delete audit log entries older than AUDIT_RETENTION_DAYS';

    public function handle(AuditLogger $audit): int
    {
        $days = max(1, (int) config('audit.retention_days', 365));
        $removed = AuditLog::query()->where('occurred_at', '<', now()->subDays($days))->delete();

        $audit->record('audit.pruned', null, ['removed' => $removed, 'retention_days' => $days]);
        $this->components->info(sprintf('%d audit entries removed.', $removed));

        return self::SUCCESS;
    }
}
