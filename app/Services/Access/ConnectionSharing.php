<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\ConnectionAccessLevel;
use App\Enums\Permission;
use App\Models\BackupSchedule;
use App\Models\ConnectionProfile;
use App\Models\ConnectionShare;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Database\DatabaseConnectionRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Grants, changes and revokes shares of a saved connection, and transfers ownership (Phase 9A).
 *
 * Callers authorize the actor (the "share" policy, or users.manage for administrators).
 * Revoking or lowering a share ends that user's session on the connection at once; work
 * they queued is refused when it runs, because the runners check access again.
 */
final class ConnectionSharing
{
    public function __construct(
        private readonly DatabaseConnectionRegistry $registry,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @throws ValidationException When the user cannot receive a share.
     */
    public function grant(User $actor, ConnectionProfile $profile, ?User $to, ConnectionAccessLevel $level): ConnectionShare
    {
        if ($level === ConnectionAccessLevel::Owner) {
            throw new InvalidArgumentException('A share is read or write.');
        }
        if ($to === null || ! $to->is_active) {
            throw ValidationException::withMessages(['user' => 'Choose an active user.']);
        }
        if ($profile->isOwnedBy($to)) {
            throw ValidationException::withMessages(['user' => 'The owner already has full access.']);
        }

        $share = ConnectionShare::query()->where('connection_profile_id', $profile->id)->where('user_id', $to->id)->first();
        $previous = $share?->access;
        if ($share === null) {
            $share = new ConnectionShare;
            $share->forceFill(['connection_profile_id' => $profile->id, 'user_id' => $to->id]);
        }
        if ($previous === $level) {
            return $share;
        }

        $share->forceFill(['access' => $level, 'granted_by' => $actor->id])->save();

        // Lowered from write to read: the open session ends and reconnects read-only.
        if ($previous === ConnectionAccessLevel::Write) {
            $this->registry->markDisconnected($to->id, $profile->id);
        }

        $this->audit->record($previous === null ? 'connection.shared' : 'connection.share_changed', $actor, [
            'connection_id' => $profile->id,
            'subject_type' => 'user',
            'subject_id' => $to->id,
            'access' => $level->value,
        ] + ($previous === null ? [] : ['previous' => $previous->value]));

        return $share;
    }

    public function revoke(User $actor, ConnectionProfile $profile, int $userId): void
    {
        $deleted = ConnectionShare::query()->where('connection_profile_id', $profile->id)->where('user_id', $userId)->delete();
        if ($deleted === 0) {
            return;
        }

        $this->registry->markDisconnected($userId, $profile->id);
        $this->audit->record('connection.share_revoked', $actor, [
            'connection_id' => $profile->id,
            'subject_type' => 'user',
            'subject_id' => $userId,
        ]);
    }

    /**
     * Give the connection to another user, for example when its owner leaves. Shares stay;
     * a share the new owner held is dropped (they own it now). Never to the actor: an
     * administrator cannot take over someone's saved credentials this way.
     *
     * @throws ValidationException
     */
    public function transfer(User $actor, ConnectionProfile $profile, ?User $to): void
    {
        if ($to === null || ! $to->is_active) {
            throw ValidationException::withMessages(['to' => 'Choose an active user.']);
        }
        if ($to->id === $actor->id) {
            throw ValidationException::withMessages(['to' => 'You cannot transfer a connection to yourself.']);
        }
        if ($profile->isOwnedBy($to)) {
            throw ValidationException::withMessages(['to' => 'This user already owns the connection.']);
        }
        if (! $to->hasPermission(Permission::ManageConnections)) {
            throw ValidationException::withMessages(['to' => 'The new owner needs the “Manage connections” permission.']);
        }

        $previousOwner = $profile->user_id;
        DB::transaction(function () use ($profile, $to): void {
            ConnectionShare::query()->where('connection_profile_id', $profile->id)->where('user_id', $to->id)->delete();
            $profile->forceFill(['user_id' => $to->id])->save();
            // Phase 9B: the connection's backup schedules run as its owner from now on.
            BackupSchedule::query()->where('connection_profile_id', $profile->id)->update(['created_by' => $to->id]);
        });

        $this->registry->markDisconnected($previousOwner, $profile->id);
        $this->audit->record('connection.ownership_transferred', $actor, [
            'connection_id' => $profile->id,
            'subject_type' => 'user',
            'subject_id' => $to->id,
            'previous_owner' => $previousOwner,
        ]);
    }
}
