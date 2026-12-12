<?php

declare(strict_types=1);

namespace App\Enums;

enum ExportStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    /** Completed, but its file was deleted after the retention time. */
    case Expired = 'expired';

    public function isFinished(): bool
    {
        return $this !== self::Queued && $this !== self::Running;
    }
}
