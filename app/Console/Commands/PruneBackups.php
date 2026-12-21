<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Data\Backup\BackupLimits;
use App\Services\Backup\BackupRetention;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\BackupStorage;
use App\Services\Backup\Process\ToolWorkspace;
use App\Services\Backup\RestoreRunner;
use Illuminate\Console\Command;

class PruneBackups extends Command
{
    protected $signature = 'backups:prune';

    protected $description = 'Delete expired backups and those past their schedule\'s "keep last", and end backups and restores whose worker stopped';

    public function handle(BackupRetention $retention, BackupRunner $backups, RestoreRunner $restores, BackupStorage $storage, BackupLimits $limits): int
    {
        $stopped = $backups->failStalled() + $restores->failStalled();
        $removed = $retention->pruneAll();
        // Leftovers of workers that were killed: partial files and private work folders.
        $storage->pruneOrphans();
        ToolWorkspace::prune(null, $limits->timeoutSeconds + 600);
        $this->components->info(sprintf('%d removed, %d stopped.', $removed, $stopped));

        return self::SUCCESS;
    }
}
