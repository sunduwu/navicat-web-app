<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\ConnectionAccessLevel;
use App\Enums\Permission;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Access\ConnectionAccess;

/**
 * Who may see, use and change a saved connection (CLAUDE.md §13.5, §21.19; Phase 9A).
 *
 * - Using a connection (view, test, connect, disconnect) needs access to it (ownership or
 *   a share) and "structure.view" on it.
 * - Editing, duplicating, deleting and sharing need ownership and "connections.manage":
 *   a shared user never reaches the stored secrets, not even through a duplicate.
 *
 * No role bypasses this, not even Super Administrator: administrators manage users and
 * shares (Users tab), not other people's credentials.
 */
class ConnectionProfilePolicy
{
    public function __construct(private readonly ConnectionAccess $access) {}

    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewStructure);
    }

    public function view(User $user, ConnectionProfile $profile): bool
    {
        return $this->access->allows($user, $profile, Permission::ViewStructure);
    }

    public function use(User $user, ConnectionProfile $profile): bool
    {
        return $this->view($user, $profile);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageConnections);
    }

    public function update(User $user, ConnectionProfile $profile): bool
    {
        return $this->access->level($user, $profile) === ConnectionAccessLevel::Owner
            && $user->hasPermission(Permission::ManageConnections);
    }

    public function duplicate(User $user, ConnectionProfile $profile): bool
    {
        return $this->update($user, $profile);
    }

    public function delete(User $user, ConnectionProfile $profile): bool
    {
        return $this->update($user, $profile);
    }

    public function share(User $user, ConnectionProfile $profile): bool
    {
        return $this->update($user, $profile);
    }
}
