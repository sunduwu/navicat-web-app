<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The export worker cleans up before each job too; this covers servers with few exports.
Schedule::command('exports:prune')->hourly();
Schedule::command('audit:prune')->daily();
// Phase 9B: backup schedules (queued for the worker) and backup retention.
Schedule::command('backups:run-due')->everyMinute()->withoutOverlapping();
Schedule::command('backups:prune')->daily();
