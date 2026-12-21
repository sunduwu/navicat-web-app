<?php

declare(strict_types=1);

namespace App\Enums\Backup;

/**
 * Why a backup was made: by hand, by a schedule, or before a restore into the original database. (Phase 9B)
 */
enum BackupKind: string
{
    case Manual = 'manual';
    case Scheduled = 'scheduled';
    case Safety = 'safety';
}
