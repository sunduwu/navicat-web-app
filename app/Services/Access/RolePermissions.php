<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\Permission;
use App\Enums\Role;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/**
 * The editable role → permission map (CLAUDE.md §12, Phase 9A).
 *
 * Stored in role_permissions, cached under one key and memoised per process. The Super
 * Administrator always has every permission and is never stored, so no edit can lock
 * the installation out.
 */
final class RolePermissions
{
    public const CACHE_KEY = 'access.role_permissions';

    /** @var array<string, list<string>>|null */
    private ?array $map = null;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Cache $cache,
    ) {}

    /**
     * @return list<Permission>
     */
    public function for(Role $role): array
    {
        if ($role === Role::SuperAdministrator) {
            return Permission::cases();
        }

        $stored = $this->map()[$role->value] ?? [];

        return array_values(array_filter(
            Permission::cases(),
            static fn (Permission $permission): bool => in_array($permission->value, $stored, true),
        ));
    }

    public function allows(Role $role, Permission $permission): bool
    {
        return $role === Role::SuperAdministrator || in_array($permission->value, $this->map()[$role->value] ?? [], true);
    }

    /**
     * @param  list<Permission>  $permissions
     * @return array{added: list<Permission>, removed: list<Permission>}
     */
    public function set(Role $role, array $permissions): array
    {
        if ($role === Role::SuperAdministrator) {
            throw new InvalidArgumentException('The Super Administrator always has every permission.');
        }

        $before = $this->for($role);
        $after = array_values(array_filter(Permission::cases(), static fn (Permission $p): bool => in_array($p, $permissions, true)));

        $this->db->transaction(function () use ($role, $after): void {
            $this->db->table('role_permissions')->where('role', $role->value)->delete();
            $this->db->table('role_permissions')->insert(array_map(
                static fn (Permission $p): array => ['role' => $role->value, 'permission' => $p->value],
                $after,
            ));
        });

        $this->flush();

        return [
            'added' => array_values(array_filter($after, static fn (Permission $p): bool => ! in_array($p, $before, true))),
            'removed' => array_values(array_filter($before, static fn (Permission $p): bool => ! in_array($p, $after, true))),
        ];
    }

    /**
     * Role value → permission values, in enum order; the Super Administrator has all.
     *
     * @return array<string, list<string>>
     */
    public function matrix(): array
    {
        $matrix = [];
        foreach (Role::cases() as $role) {
            $matrix[$role->value] = array_map(static fn (Permission $p): string => $p->value, $this->for($role));
        }

        return $matrix;
    }

    public function flush(): void
    {
        $this->map = null;
        $this->cache->forget(self::CACHE_KEY);
    }

    /**
     * @return array<string, list<string>>
     */
    private function map(): array
    {
        if ($this->map !== null) {
            return $this->map;
        }

        /** @var array<string, list<string>> $map */
        $map = $this->cache->rememberForever(self::CACHE_KEY, function (): array {
            $map = [];
            foreach ($this->db->table('role_permissions')->get(['role', 'permission']) as $row) {
                $map[(string) $row->role][] = (string) $row->permission;
            }

            return $map;
        });

        return $this->map = $map;
    }
}
