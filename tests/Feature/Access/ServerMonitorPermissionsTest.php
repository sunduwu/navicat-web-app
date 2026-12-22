<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\ConnectionAccessLevel;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\ConnectionProfile;
use App\Models\ConnectionShare;
use App\Models\User;
use App\Services\Access\ConnectionAccess;
use App\Services\Access\RolePermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 9C: the two server monitor permissions, on new and on existing installations.
 */
class ServerMonitorPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private const BOTH = ['server.monitor', 'server.kill'];

    public function test_administrators_and_dbas_have_both_by_default(): void
    {
        $permissions = $this->app->make(RolePermissions::class);

        foreach ([Role::SuperAdministrator, Role::Administrator, Role::DatabaseAdministrator] as $role) {
            $this->assertTrue($permissions->allows($role, Permission::MonitorServers), $role->value);
            $this->assertTrue($permissions->allows($role, Permission::KillSessions), $role->value);
        }
        foreach ([Role::Developer, Role::ReadOnly] as $role) {
            $this->assertFalse($permissions->allows($role, Permission::MonitorServers), $role->value);
            $this->assertFalse($permissions->allows($role, Permission::KillSessions), $role->value);
        }
    }

    public function test_the_migration_adds_them_to_an_edited_map_and_changes_nothing_else(): void
    {
        DB::table('role_permissions')->whereIn('permission', self::BOTH)->delete();
        DB::table('role_permissions')->where(['role' => 'dba', 'permission' => 'database.backup'])->delete();
        $developer = $this->stored('developer');

        $this->migrateUp();
        $this->migrateUp();

        $this->assertSame([], array_diff(self::BOTH, $this->stored('dba')));
        $this->assertSame([], array_diff(self::BOTH, $this->stored('admin')));
        $this->assertNotContains('database.backup', $this->stored('dba'));
        $this->assertSame($developer, $this->stored('developer'));
    }

    public function test_the_migration_clears_the_cached_map(): void
    {
        DB::table('role_permissions')->whereIn('permission', self::BOTH)->delete();
        $permissions = $this->app->make(RolePermissions::class);
        $permissions->flush();
        $this->assertFalse($permissions->allows(Role::DatabaseAdministrator, Permission::MonitorServers));

        $this->migrateUp();
        $this->app->forgetInstance(RolePermissions::class);
        $this->app->forgetScopedInstances();

        $this->assertTrue($this->app->make(RolePermissions::class)->allows(Role::DatabaseAdministrator, Permission::MonitorServers));
    }

    public function test_a_write_share_keeps_them_and_a_read_share_does_not(): void
    {
        $profile = ConnectionProfile::factory()->create();
        $access = $this->app->make(ConnectionAccess::class);

        foreach ([[ConnectionAccessLevel::Write, true], [ConnectionAccessLevel::Read, false]] as [$level, $expected]) {
            $dba = User::factory()->role(Role::DatabaseAdministrator)->create();
            ConnectionShare::query()->insert(['connection_profile_id' => $profile->id, 'user_id' => $dba->id, 'access' => $level->value, 'granted_by' => $profile->user_id, 'created_at' => now(), 'updated_at' => now()]);

            $held = $access->permissions($dba, $profile);
            $this->assertSame($expected, in_array(Permission::MonitorServers, $held, true), $level->value);
            $this->assertSame($expected, in_array(Permission::KillSessions, $held, true), $level->value);
        }
    }

    /**
     * @return list<string>
     */
    private function stored(string $role): array
    {
        return array_values(DB::table('role_permissions')->where('role', $role)->orderBy('permission')->pluck('permission')->map(static fn (mixed $value): string => (string) $value)->all());
    }

    private function migrateUp(): void
    {
        $migration = require database_path('migrations/2026_12_24_000100_add_server_monitor_permissions.php');
        $this->assertInstanceOf(Migration::class, $migration);
        $this->assertTrue(method_exists($migration, 'up'));
        $migration->up();
    }
}
