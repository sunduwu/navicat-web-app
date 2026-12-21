<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Models\BackupSchedule;
use App\Models\DatabaseBackup;
use App\Models\DatabaseRestore;
use App\Models\User;
use App\Services\Backup\BackupAccess;
use Illuminate\Support\Carbon;

/**
 * JSON of backups, restores and schedules (Phase 9B). Never a file path, a checksum or
 * anything about the connection's login.
 */
final readonly class BackupPresenter
{
    public function __construct(private BackupAccess $access) {}

    /**
     * @return array<string, mixed>
     */
    public function backup(DatabaseBackup $backup, User $user): array
    {
        return [
            'id' => $backup->id,
            'connection' => $backup->connection_profile_id === null ? null : ['id' => $backup->connection_profile_id, 'name' => $backup->connectionProfile->name ?? $backup->connection_name],
            'connectionName' => $backup->connection_name,
            'engine' => $backup->engine->value,
            'serverVersion' => $backup->server_version,
            'database' => $backup->database,
            'tables' => $backup->tables,
            'content' => $backup->content->value,
            'kind' => $backup->kind->value,
            'status' => $backup->status->value,
            'phase' => $backup->phase,
            'currentObject' => $backup->current_object,
            'bytes' => $backup->bytes,
            'errorCode' => $backup->error_code,
            'error' => $backup->error,
            'createdBy' => ['id' => $backup->created_by, 'name' => $backup->creator->name],
            'scheduleId' => $backup->schedule_id,
            'tool' => $backup->tool,
            'toolVersion' => $backup->tool_version,
            'createdAt' => self::time($backup->created_at),
            'startedAt' => self::time($backup->started_at),
            'finishedAt' => self::time($backup->finished_at),
            'expiresAt' => self::time($backup->expires_at),
            'cancelRequested' => $backup->cancel_requested_at !== null,
            'canDownload' => $this->access->canDownload($user, $backup),
            'canDelete' => $this->access->canDelete($user, $backup) && ! $backup->status->isPending(),
            'canRestore' => $this->access->canRestoreFrom($user, $backup),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function restore(DatabaseRestore $restore): array
    {
        return [
            'id' => $restore->id,
            'backupId' => $restore->backup_id,
            'backup' => ['database' => $restore->backup->database, 'engine' => $restore->backup->engine->value, 'content' => $restore->backup->content->value],
            'connection' => $restore->target_connection_id === null ? null : ['id' => $restore->target_connection_id, 'name' => $restore->target_connection_name],
            'connectionName' => $restore->target_connection_name,
            'targetDatabase' => $restore->target_database,
            'mode' => $restore->mode->value,
            'keepOwners' => $restore->keep_owners,
            'safetyBackupId' => $restore->safety_backup_id,
            'status' => $restore->status->value,
            'phase' => $restore->phase,
            'currentObject' => $restore->current_object,
            'bytes' => $restore->bytes,
            'warnings' => $restore->warnings ?? [],
            'errorCode' => $restore->error_code,
            'error' => $restore->error,
            'createdAt' => self::time($restore->created_at),
            'startedAt' => self::time($restore->started_at),
            'finishedAt' => self::time($restore->finished_at),
            'cancelRequested' => $restore->cancel_requested_at !== null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function schedule(BackupSchedule $schedule): array
    {
        return [
            'id' => $schedule->id,
            'connectionId' => $schedule->connection_profile_id,
            'database' => $schedule->database,
            'tables' => $schedule->tables,
            'content' => $schedule->content->value,
            'frequency' => $schedule->frequency->value,
            'weekday' => $schedule->weekday,
            'time' => $schedule->time,
            'keepLast' => $schedule->keep_last,
            'keepDays' => $schedule->keep_days,
            'enabled' => $schedule->enabled,
            'createdBy' => ['id' => $schedule->created_by, 'name' => $schedule->creator->name],
            'lastRunAt' => self::time($schedule->last_run_at),
            'lastStatus' => $schedule->last_status,
            'nextRunAt' => self::time($schedule->next_run_at),
        ];
    }

    private static function time(?Carbon $time): ?string
    {
        return $time?->toIso8601String();
    }
}
