<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ConnectionProfile;
use App\Models\User;

/**
 * Saved connections are private to their owner (CLAUDE.md §13.5, §21.19).
 *
 * - Using a connection (view, test, connect, disconnect) needs ownership and the
 *   "structure.view" permission.
 * - Creating, editing, duplicating or deleting needs ownership and "connections.manage".
 *
 * No role bypasses ownership, not even Super Administrator: administrators manage
 * users, not other people's credentials. Sharing connections with other users is part
 * of Phase 9 (user permissions).
 */
class ConnectionProfilePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewStructure);
    }

    public function view(User $user, ConnectionProfile $profile): bool
    {
        return $profile->isOwnedBy($user) && $user->hasPermission(Permission::ViewStructure);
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
        return $profile->isOwnedBy($user) && $user->hasPermission(Permission::ManageConnections);
    }

    public function duplicate(User $user, ConnectionProfile $profile): bool
    {
        return $this->update($user, $profile);
    }

    public function delete(User $user, ConnectionProfile $profile): bool
    {
        return $this->update($user, $profile);
    }
}
