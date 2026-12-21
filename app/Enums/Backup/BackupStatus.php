<?php

declare(strict_types=1);

namespace App\Enums\Backup;

/**
 * The state of one backup. (Phase 9B)
 */
enum BackupStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    /** Queued or running. */
    public function isPending(): bool
    {
        return $this === self::Queued || $this === self::Running;
    }
}
