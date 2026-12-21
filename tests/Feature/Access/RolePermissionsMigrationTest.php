<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Permission;
use App\Enums\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RolePermissionsMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_seeds_todays_map(): void
    {
        foreach (Role::cases() as $role) {
            if ($role === Role::SuperAdministrator) {
                $this->assertSame(0, DB::table('role_permissions')->where('role', $role->value)->count());

                continue;
            }

            $stored = DB::table('role_permissions')->where('role', $role->value)->pluck('permission')->sort()->values()->all();
            $expected = collect($role->defaultPermissions())->map(static fn (Permission $p): string => $p->value)->sort()->values()->all();
            $this->assertSame($expected, $stored, $role->value);
        }

        $this->assertTrue(DB::table('role_permissions')->where(['role' => 'admin', 'permission' => 'audit.view'])->exists());
        $this->assertFalse(DB::table('role_permissions')->where(['role' => 'dba', 'permission' => 'audit.view'])->exists());
    }
}
