<?php

declare(strict_types=1);

namespace App\Enums\Backup;

/**
 * What a backup holds. (Phase 9B)
 */
enum BackupContent: string
{
    case Both = 'both';
    case Structure = 'structure';
    case Data = 'data';
}
