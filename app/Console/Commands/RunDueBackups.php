<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Backup\BackupScheduleService;
use Illuminate\Console\Command;

class RunDueBackups extends Command
{
    protected $signature = 'backups:run-due';

    protected $description = 'Queue the backups of every schedule that is due (run every minute by the scheduler)';

    public function handle(BackupScheduleService $schedules): int
    {
        $this->components->info(sprintf('%d backups queued.', $schedules->runDue()));

        return self::SUCCESS;
    }
}
