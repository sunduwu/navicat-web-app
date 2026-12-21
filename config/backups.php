<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Database backups (Phase 9B)
|--------------------------------------------------------------------------
|
| Backups are made by the engines' own tools, run by the background worker without a
| shell. Each tool is set by its absolute path; nothing is looked up on PATH, and the
| file name must be the tool's own (mysqldump, pg_dump, …, with .exe on Windows).
| SQLite and CockroachDB backups are built in and need no tool.
|
*/

$path = static fn (string $key): ?string => ($value = env($key)) === null || trim((string) $value) === '' ? null : (string) $value;

return [
    'tools' => [
        'mysqldump' => $path('BACKUP_MYSQLDUMP'),
        'mysql' => $path('BACKUP_MYSQL'),
        'pg_dump' => $path('BACKUP_PG_DUMP'),
        'pg_restore' => $path('BACKUP_PG_RESTORE'),
    ],

    // Where backup files are kept: never inside public/.
    'path' => $path('BACKUP_PATH') ?? storage_path('app/backups'),

    // Seconds one backup or restore may run.
    'timeout_seconds' => (int) env('BACKUP_TIMEOUT', 7200),

    // A backup does not start, and stops, when free space would fall below this.
    'min_free_mb' => (int) env('BACKUP_MIN_FREE_MB', 2048),

    // Total size all backups may take.
    'max_total_gb' => (int) env('BACKUP_MAX_TOTAL_GB', 20),

    // Days the safety backup taken before a restore into the original is kept.
    'safety_days' => (int) env('BACKUP_SAFETY_DAYS', 7),

    // Backups one user may have queued or running at once.
    'max_pending' => (int) env('BACKUP_MAX_PENDING', 3),
];
