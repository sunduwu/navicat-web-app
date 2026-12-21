<?php

declare(strict_types=1);

namespace App\Enums\Backup;

/**
 * Where a restore writes: a new database, or the backup's own database. (Phase 9B)
 */
enum RestoreMode: string
{
    case NewDatabase = 'new';
    case Original = 'original';
}
