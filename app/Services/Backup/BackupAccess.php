<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Enums\Backup\BackupStatus;
use App\Enums\Backup\RestoreStatus;
use App\Enums\Permission;
use App\Models\DatabaseBackup;
use App\Models\DatabaseRestore;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Who may see, download, delete and restore from a backup (Phase 9B). A backup of a
 * live connection belongs to whoever may back that connection up (its owner); one whose
 * connection was deleted stays with its creator, while they are active and their role
 * still holds database.backup.
 */
final class BackupAccess
{
    public function canSee(User $user, DatabaseBackup $backup): bool
    {
        if (! $user->is_active) {
            return false;
        }

        $profile = $backup->connectionProfile;
        if ($profile !== null) {
            return Gate::forUser($user)->allows(Permission::BackupDatabases->value, $profile);
        }

        return $backup->created_by === $user->id && Gate::forUser($user)->allows(Permission::BackupDatabases->value);
    }

    public function canDownload(User $user, DatabaseBackup $backup): bool
    {
        return $backup->status === BackupStatus::Completed && $this->canSee($user, $backup);
    }

    public function canRestoreFrom(User $user, DatabaseBackup $backup): bool
    {
        return $backup->status === BackupStatus::Completed && $this->canSee($user, $backup);
    }

    public function canDelete(User $user, DatabaseBackup $backup): bool
    {
        if (! $user->is_active || ! ($this->canSee($user, $backup) || $backup->created_by === $user->id)) {
            return false;
        }

        return ! $this->isProtected($backup);
    }

    /**
     * Nobody deletes a backup while a restore reads it, nor a safety backup while its
     * restore runs (it is the way back).
     */
    public function isProtected(DatabaseBackup $backup): bool
    {
        return DatabaseRestore::query()
            ->where(static fn ($query) => $query->where('backup_id', $backup->id)->orWhere('safety_backup_id', $backup->id))
            ->whereIn('status', [RestoreStatus::Queued->value, RestoreStatus::Running->value])
            ->exists();
    }
}
