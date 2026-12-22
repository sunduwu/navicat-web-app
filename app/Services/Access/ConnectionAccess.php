<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\ConnectionAccessLevel;
use App\Enums\Permission;
use App\Models\ConnectionProfile;
use App\Models\ConnectionShare;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one place that decides what a user may do on a saved connection (Phase 9A).
 *
 * - Owner: the role's permissions.
 * - Write share: the role's permissions, minus the owner-only ones (managing the
 *   connection, backup and restore). The server monitor stays: such a user can run the
 *   same statements in the SQL editor.
 * - Read share: the role's permissions limited to viewing structure, running SQL (in
 *   read-only mode; not on SQL Server, which has none) and exporting.
 *
 * Inactive users have no access. A deactivated owner does not end the shares.
 */
final class ConnectionAccess
{
    /** What a write share never grants. */
    private const OWNER_ONLY = [Permission::ManageConnections, Permission::BackupDatabases, Permission::RestoreDatabases];

    /** The most a read share grants. */
    private const READ_SHARE = [Permission::ViewStructure, Permission::ExecuteSql, Permission::ExportData];

    public function level(User $user, ConnectionProfile $profile): ?ConnectionAccessLevel
    {
        if (! $user->is_active) {
            return null;
        }

        if ($profile->isOwnedBy($user)) {
            return ConnectionAccessLevel::Owner;
        }

        $access = ConnectionShare::query()
            ->where('connection_profile_id', $profile->id)
            ->where('user_id', $user->id)
            ->value('access');

        return $access === null ? null : ConnectionAccessLevel::tryFrom((string) ($access instanceof ConnectionAccessLevel ? $access->value : $access));
    }

    public function allows(User $user, ConnectionProfile $profile, Permission $permission): bool
    {
        return in_array($permission, $this->permissions($user, $profile), true);
    }

    /**
     * The user's effective permissions on this connection, in enum order.
     *
     * @return list<Permission>
     */
    public function permissions(User $user, ConnectionProfile $profile): array
    {
        $level = $this->level($user, $profile);
        if ($level === null) {
            return [];
        }

        $held = array_values(array_filter(Permission::cases(), $user->hasPermission(...)));

        return match ($level) {
            ConnectionAccessLevel::Owner => $held,
            ConnectionAccessLevel::Write => array_values(array_filter($held, static fn (Permission $p): bool => ! in_array($p, self::OWNER_ONLY, true))),
            ConnectionAccessLevel::Read => array_values(array_filter(
                $held,
                // SQL Server has no read-only session mode, so a read share there runs no SQL.
                static fn (Permission $p): bool => in_array($p, self::READ_SHARE, true)
                    && ($p !== Permission::ExecuteSql || $profile->type->runsReadOnlyQueries()),
            )),
        };
    }

    /**
     * Connections the user owns or that are shared with them.
     *
     * @return Builder<ConnectionProfile>
     */
    public function accessible(User $user): Builder
    {
        $query = ConnectionProfile::query();
        if (! $user->is_active) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(static function (Builder $query) use ($user): void {
            $query->where('user_id', $user->id)
                ->orWhereIn('id', ConnectionShare::query()->select('connection_profile_id')->where('user_id', $user->id));
        });
    }
}
