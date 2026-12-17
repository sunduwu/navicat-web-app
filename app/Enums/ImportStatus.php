<?php

declare(strict_types=1);

namespace App\Enums;

enum ImportStatus: string
{
    case Uploading = 'uploading';
    /** A worker reads, or will read, the start of the file. */
    case Inspecting = 'inspecting';
    /** Waiting for the user's choices. */
    case Ready = 'ready';
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isFinished(): bool
    {
        return in_array($this, [self::Completed, self::Failed, self::Cancelled], true);
    }

    /** Whether a worker has it or will get it. */
    public function isWorking(): bool
    {
        return in_array($this, [self::Inspecting, self::Queued, self::Running], true);
    }
}
