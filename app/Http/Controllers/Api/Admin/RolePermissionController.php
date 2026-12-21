<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\Permission;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateRolePermissionsRequest;
use App\Services\Access\RolePermissions;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The Roles & Permissions tab (Phase 9A): readable by users.manage holders, edited by the
 * Super Administrator only. The Super Administrator role itself is never editable.
 */
class RolePermissionController extends Controller
{
    public function __construct(
        private readonly RolePermissions $roles,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'roles' => array_map(static fn (Role $role): array => [
                'value' => $role->value,
                'label' => $role->label(),
                'editable' => $role !== Role::SuperAdministrator,
            ], Role::cases()),
            'permissions' => array_map(static fn (Permission $p): array => ['value' => $p->value, 'label' => $p->label()], Permission::cases()),
            'matrix' => $this->roles->matrix(),
            'canEdit' => $request->user()?->isSuperAdministrator() === true,
        ]);
    }

    public function update(UpdateRolePermissionsRequest $request, string $role): JsonResponse
    {
        $target = Role::tryFrom($role);
        abort_if($target === null, 404);
        if ($target === Role::SuperAdministrator) {
            throw ValidationException::withMessages(['role' => 'The Super Administrator always has every permission.']);
        }

        $diff = $this->roles->set($target, $request->permissions());
        $values = static fn (array $permissions): array => array_map(static fn (Permission $p): string => $p->value, $permissions);

        if ($diff['added'] !== [] || $diff['removed'] !== []) {
            $this->audit->record('role_permissions.changed', $request->user(), [
                'role' => $target->value,
                'added' => implode(',', $values($diff['added'])),
                'removed' => implode(',', $values($diff['removed'])),
            ]);
        }

        return response()->json(['added' => $values($diff['added']), 'removed' => $values($diff['removed']), 'matrix' => $this->roles->matrix()]);
    }
}
