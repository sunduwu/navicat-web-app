<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\Backup\BackupKind;
use App\Enums\Backup\BackupStatus;
use App\Enums\Backup\RestoreStatus;
use App\Enums\ImportStatus;
use App\Models\ConnectionProfile;
use App\Models\DatabaseBackup;
use App\Models\DatabaseRestore;
use App\Models\DataExport;
use App\Models\DataImport;
use Illuminate\Support\Carbon;

/**
 * Exports, imports, backups and restores that run or wait on one connection, of every
 * user, for the server monitor (Phase 9C). A restore belongs to the connection it
 * writes to.
 */
final class ConnectionJobs
{
    private const LIMIT = 100;

    /**
     * Running jobs first, then the oldest.
     *
     * @return list<array{kind: string, id: string, name: string, user: string, status: string, progress: string|null, startedAt: string|null}>
     */
    public function pending(ConnectionProfile $profile): array
    {
        $jobs = [];

        foreach (DataExport::query()->pending()->where('connection_profile_id', $profile->id)->with('user:id,name')->oldest()->limit(self::LIMIT)->get() as $export) {
            $jobs[] = $this->job('export', $export->id, $export->name, $export->user->name, $export->status->value, $this->rows($export->rows_written), $export->started_at);
        }

        // Uploading and ready imports wait for their user, not for a worker.
        $working = array_values(array_filter(ImportStatus::cases(), static fn (ImportStatus $status): bool => $status->isWorking()));
        foreach (DataImport::query()->whereIn('status', $working)->where('connection_profile_id', $profile->id)->with('user:id,name')->oldest()->limit(self::LIMIT)->get() as $import) {
            $progress = $import->rows_read > 0 ? $this->rows($import->rows_read) : ($import->statements_run > 0 ? number_format($import->statements_run).' statements' : null);
            $jobs[] = $this->job('import', $import->id, $import->name, $import->user->name, $import->status->value, $progress, $import->started_at);
        }

        foreach (DatabaseBackup::query()->whereIn('status', [BackupStatus::Queued, BackupStatus::Running])->where('connection_profile_id', $profile->id)->with('creator:id,name')->oldest()->limit(self::LIMIT)->get() as $backup) {
            $name = $backup->database.($backup->kind === BackupKind::Safety ? ' (safety backup)' : '');
            $jobs[] = $this->job('backup', $backup->id, $name, $backup->creator->name, $backup->status->value, $this->bytes($backup->bytes), $backup->started_at);
        }

        foreach (DatabaseRestore::query()->whereIn('status', [RestoreStatus::Queued, RestoreStatus::Running])->where('target_connection_id', $profile->id)->with('creator:id,name')->oldest()->limit(self::LIMIT)->get() as $restore) {
            $jobs[] = $this->job('restore', $restore->id, $restore->target_database, $restore->creator->name, $restore->status->value, $this->bytes($restore->bytes), $restore->started_at);
        }

        usort($jobs, static fn (array $a, array $b): int => [$a['startedAt'] === null, $a['startedAt']] <=> [$b['startedAt'] === null, $b['startedAt']]);

        return $jobs;
    }

    /**
     * @return array{kind: string, id: string, name: string, user: string, status: string, progress: string|null, startedAt: string|null}
     */
    private function job(string $kind, string $id, string $name, string $user, string $status, ?string $progress, ?Carbon $startedAt): array
    {
        return ['kind' => $kind, 'id' => $id, 'name' => $name, 'user' => $user, 'status' => $status, 'progress' => $progress, 'startedAt' => $startedAt?->toIso8601String()];
    }

    private function rows(?int $rows): ?string
    {
        return $rows === null || $rows === 0 ? null : number_format($rows).' rows';
    }

    private function bytes(?int $bytes): ?string
    {
        if ($bytes === null || $bytes === 0) {
            return null;
        }

        // Not Number::fileSize(): it needs the intl extension.
        $size = (float) $bytes;
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        for ($unit = 0; $size >= 1024 && $unit < count($units) - 1; $unit++) {
            $size /= 1024;
        }

        return number_format($size).' '.$units[$unit];
    }
}
