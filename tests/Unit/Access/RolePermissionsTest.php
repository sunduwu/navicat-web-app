<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\User;
use App\Services\Access\RolePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class RolePermissionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_administrator_always_has_everything(): void
    {
        DB::table('role_permissions')->delete();
        app(RolePermissions::class)->flush();

        $user = User::factory()->role(Role::SuperAdministrator)->create();

        foreach (Permission::cases() as $permission) {
            $this->assertTrue($user->hasPermission($permission), $permission->value);
        }
        $this->assertSame(Permission::cases(), app(RolePermissions::class)->for(Role::SuperAdministrator));
    }

    public function test_set_reports_added_and_removed_and_takes_effect_at_once(): void
    {
        $developer = User::factory()->role(Role::Developer)->create();
        $this->assertFalse($developer->hasPermission(Permission::ImportData));
        $this->assertTrue($developer->hasPermission(Permission::ModifyRecords));

        $diff = app(RolePermissions::class)->set(Role::Developer, [
            Permission::ViewStructure, Permission::ExecuteSql, Permission::ExportData, Permission::ImportData,
        ]);

        $this->assertSame([Permission::ImportData], $diff['added']);
        $this->assertSame([Permission::ModifyRecords], $diff['removed']);
        $this->assertTrue($developer->hasPermission(Permission::ImportData));
        $this->assertFalse($developer->hasPermission(Permission::ModifyRecords));
        $this->assertSame(4, DB::table('role_permissions')->where('role', 'developer')->count());
    }

    /**
     * A queue worker lives across many jobs: a matrix saved by the web process must reach
     * the next job it runs (review finding: the memo outlived the change).
     */
    public function test_a_change_saved_elsewhere_reaches_the_next_job_of_a_long_lived_worker(): void
    {
        $developer = User::factory()->role(Role::Developer)->create();
        $this->assertTrue($developer->hasPermission(Permission::ExportData));

        // Another process (the web request) saves the matrix: a separate instance clears the cache.
        $web = new RolePermissions(app('db')->connection(), app('cache')->store());
        $web->set(Role::Developer, [Permission::ViewStructure]);

        // The worker finishes a job; Laravel resets scoped instances before the next one.
        app()->forgetScopedInstances();

        $this->assertFalse($developer->fresh()?->hasPermission(Permission::ExportData));
    }

    public function test_super_administrator_cannot_be_edited(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(RolePermissions::class)->set(Role::SuperAdministrator, []);
    }

    public function test_matrix_lists_every_role(): void
    {
        $matrix = app(RolePermissions::class)->matrix();

        $this->assertSame(array_map(static fn (Role $r): string => $r->value, Role::cases()), array_keys($matrix));
        $this->assertSame(array_map(static fn (Permission $p): string => $p->value, Permission::cases()), $matrix['super_admin']);
        $this->assertSame(['structure.view'], $matrix['read_only']);
    }
}
