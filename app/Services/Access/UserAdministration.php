<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\Role;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Database\DatabaseConnectionRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Account management by administrators (Phase 9A, spec §4.2).
 *
 * Escalation rules, all enforced here (the UI only mirrors them):
 * - nobody changes their own role or deactivates themselves;
 * - only a Super Administrator manages Super Administrators or gives that role;
 * - anyone else manages only users whose role's permissions they all hold themselves,
 *   and gives only such roles (an Administrator without schema.modify cannot make a DBA);
 * - at least one active Super Administrator remains.
 */
final class UserAdministration
{
    public const SELF = 'You cannot change your own role or deactivate yourself.';

    public const SUPER_ONLY = 'Only a Super Administrator can manage Super Administrators.';

    public const NOT_SUBSET = 'That role has permissions you do not have.';

    public const LAST_SUPER = 'At least one active Super Administrator must remain.';

    public function __construct(
        private readonly RolePermissions $roles,
        private readonly DatabaseConnectionRegistry $registry,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @throws ValidationException
     */
    public function assertCanManage(User $actor, User $target, string $field = 'user'): void
    {
        if ($target->isSuperAdministrator() && ! $actor->isSuperAdministrator()) {
            throw ValidationException::withMessages([$field => self::SUPER_ONLY]);
        }
        if (! $this->holdsAll($actor, $target->role)) {
            throw ValidationException::withMessages([$field => self::NOT_SUBSET]);
        }
    }

    /**
     * @throws ValidationException
     */
    public function assertCanAssign(User $actor, Role $role): void
    {
        if ($role === Role::SuperAdministrator && ! $actor->isSuperAdministrator()) {
            throw ValidationException::withMessages(['role' => self::SUPER_ONLY]);
        }
        if (! $this->holdsAll($actor, $role)) {
            throw ValidationException::withMessages(['role' => self::NOT_SUBSET]);
        }
    }

    /**
     * The roles this actor may give, in enum order.
     *
     * @return list<Role>
     */
    public function assignable(User $actor): array
    {
        return array_values(array_filter(
            Role::cases(),
            fn (Role $role): bool => ($role !== Role::SuperAdministrator || $actor->isSuperAdministrator()) && $this->holdsAll($actor, $role),
        ));
    }

    /**
     * @throws ValidationException
     */
    public function create(User $actor, string $name, string $email, Role $role, #[SensitiveParameter] string $password): User
    {
        $this->assertCanAssign($actor, $role);

        $user = new User(['name' => $name, 'email' => $email, 'password' => $password]);
        $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => true, 'email_verified_at' => now()])->save();

        $this->audit->record('user.created', $actor, ['subject_type' => 'user', 'subject_id' => $user->id, 'role' => $role->value]);

        return $user;
    }

    /**
     * @throws ValidationException
     */
    public function update(User $actor, User $target, string $name, string $email, Role $role): User
    {
        $this->assertCanManage($actor, $target);
        $previous = $target->role;

        if ($role !== $previous) {
            if ($actor->is($target)) {
                throw ValidationException::withMessages(['role' => self::SELF]);
            }
            $this->assertCanAssign($actor, $role);
            if ($previous === Role::SuperAdministrator && $target->is_active) {
                $this->assertAnotherActiveSuper($target, 'role');
            }
        }

        $target->forceFill(['name' => $name, 'email' => $email, 'role' => $role])->save();

        $this->audit->record('user.updated', $actor, ['subject_type' => 'user', 'subject_id' => $target->id]);
        if ($role !== $previous) {
            $this->audit->record('user.role_changed', $actor, ['subject_type' => 'user', 'subject_id' => $target->id, 'role' => $role->value, 'previous' => $previous->value]);
        }

        return $target;
    }

    /**
     * @throws ValidationException
     */
    public function deactivate(User $actor, User $target): User
    {
        if ($actor->is($target)) {
            throw ValidationException::withMessages(['user' => self::SELF]);
        }
        $this->assertCanManage($actor, $target);
        if ($target->isSuperAdministrator() && $target->is_active) {
            $this->assertAnotherActiveSuper($target, 'user');
        }

        $target->forceFill(['is_active' => false])->setRememberToken(Str::random(60));
        $target->save();
        $this->endSessions($target);

        $this->audit->record('user.deactivated', $actor, ['subject_type' => 'user', 'subject_id' => $target->id]);

        return $target;
    }

    /**
     * @throws ValidationException
     */
    public function reactivate(User $actor, User $target): User
    {
        $this->assertCanManage($actor, $target);
        $target->forceFill(['is_active' => true])->save();

        $this->audit->record('user.reactivated', $actor, ['subject_type' => 'user', 'subject_id' => $target->id]);

        return $target;
    }

    /**
     * The administrator types a temporary password; the user must change it at the next
     * sign-in and their sessions end now.
     *
     * @throws ValidationException
     */
    public function resetPassword(User $actor, User $target, #[SensitiveParameter] string $password): User
    {
        $this->assertCanManage($actor, $target);

        $target->forceFill(['password' => $password, 'must_change_password' => true, 'password_reset_at' => now()])->setRememberToken(Str::random(60));
        $target->save();
        $this->endSessions($target);

        $this->audit->record('user.password_reset', $actor, ['subject_type' => 'user', 'subject_id' => $target->id]);

        return $target;
    }

    private function holdsAll(User $actor, Role $role): bool
    {
        if ($actor->isSuperAdministrator()) {
            return true;
        }

        foreach ($this->roles->for($role) as $permission) {
            if (! $actor->hasPermission($permission)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @throws ValidationException
     */
    private function assertAnotherActiveSuper(User $target, string $field): void
    {
        $others = User::query()
            ->where('role', Role::SuperAdministrator->value)
            ->where('is_active', true)
            ->whereKeyNot($target->id)
            ->exists();

        if (! $others) {
            throw ValidationException::withMessages([$field => self::LAST_SUPER]);
        }
    }

    private function endSessions(User $user): void
    {
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $this->registry->forgetUser($user->id);
    }
}
