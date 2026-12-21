<?php

declare(strict_types=1);

namespace App\Services\Backup;

use RuntimeException;

/**
 * A backup or restore was stopped: cancelled by the user, or out of time.
 */
final class BackupStopped extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason === 'timeout' ? 'This took longer than the time allowed.' : 'Cancelled.');
    }
}
