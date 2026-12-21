<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Enums\Backup\BackupStatus;
use App\Models\BackupSchedule;
use App\Models\DatabaseBackup;
use App\Services\Audit\AuditLogger;

/**
 * How long backups are kept (Phase 9B): a schedule keeps its newest "keep last"
 * backups, and every backup goes when its expiry date passes. Manual backups have no
 * expiry; a safety backup is never removed while its restore runs.
 */
class BackupRetention
{
    public function __construct(
        private readonly BackupStorage $storage,
        private readonly BackupAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Removes the schedule's backups past its rules. Returns how many went.
     */
    public function prune(BackupSchedule $schedule): int
    {
        $removed = 0;
        foreach (DatabaseBackup::query()->where('schedule_id', $schedule->id)->where('expires_at', '<=', now())->get() as $backup) {
            $removed += $this->remove($backup);
        }

        if ($schedule->keep_last !== null) {
            $surplus = DatabaseBackup::query()->where('schedule_id', $schedule->id)
                ->where('status', BackupStatus::Completed->value)
                ->orderByDesc('created_at')->orderByDesc('id')
                ->skip($schedule->keep_last)->take(PHP_INT_MAX)->get();
            foreach ($surplus as $backup) {
                $removed += $this->remove($backup);
            }
        }

        return $removed;
    }

    /**
     * Every expired backup and every schedule's surplus.
     */
    public function pruneAll(): int
    {
        $removed = 0;
        DatabaseBackup::query()->where('expires_at', '<=', now())->orderBy('id')->chunkById(200, function ($backups) use (&$removed): void {
            foreach ($backups as $backup) {
                $removed += $this->remove($backup);
            }
        });
        foreach (BackupSchedule::query()->get() as $schedule) {
            $removed += $this->prune($schedule);
        }

        if ($removed > 0) {
            $this->audit->record('backups.pruned', null, ['removed' => $removed]);
        }

        return $removed;
    }

    private function remove(DatabaseBackup $backup): int
    {
        if ($backup->status->isPending() || $this->access->isProtected($backup)) {
            return 0;
        }

        $this->storage->discard($backup);
        $backup->delete();

        return 1;
    }
}
