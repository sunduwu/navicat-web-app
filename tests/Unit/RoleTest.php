<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\Permission;
use App\Enums\Role;
use PHPUnit\Framework\TestCase;

class RoleTest extends TestCase
{
    public function test_default_role_is_read_only(): void
    {
        $this->assertSame(Role::ReadOnly, Role::default());
    }

    public function test_read_only_can_only_view_structure(): void
    {
        $this->assertSame([Permission::ViewStructure], Role::ReadOnly->defaultPermissions());
    }

    public function test_super_administrator_has_every_permission(): void
    {
        $this->assertSame(Permission::cases(), Role::SuperAdministrator->defaultPermissions());
    }

    public function test_only_administrators_manage_users(): void
    {
        $this->assertTrue(in_array(Permission::ManageUsers, Role::Administrator->defaultPermissions(), true));
        $this->assertFalse(in_array(Permission::ManageUsers, Role::DatabaseAdministrator->defaultPermissions(), true));
        $this->assertFalse(in_array(Permission::ManageUsers, Role::Developer->defaultPermissions(), true));
    }

    public function test_developers_cannot_change_schemas_or_restore(): void
    {
        $this->assertFalse(in_array(Permission::ModifySchema, Role::Developer->defaultPermissions(), true));
        $this->assertFalse(in_array(Permission::RestoreDatabases, Role::Developer->defaultPermissions(), true));
    }

    public function test_every_role_has_a_label(): void
    {
        foreach (Role::cases() as $role) {
            $this->assertNotSame('', $role->label());
        }
    }
}
