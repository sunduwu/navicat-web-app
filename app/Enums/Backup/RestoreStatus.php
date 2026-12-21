<?php

declare(strict_types=1);

namespace App\Enums\Backup;

/**
 * The state of one restore. (Phase 9B)
 */
enum RestoreStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    case CompletedWithWarnings = 'completed_with_warnings';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isPending(): bool
    {
        return $this === self::Queued || $this === self::Running;
    }
}
