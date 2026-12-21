<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Enums\ConnectionAccessLevel;
use App\Enums\DatabaseType;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\ConnectionProfile;
use App\Models\ConnectionShare;
use App\Models\User;
use App\Services\Access\ConnectionAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class ConnectionAccessTest extends TestCase
{
    use RefreshDatabase;

    private function share(ConnectionProfile $profile, User $user, ConnectionAccessLevel $level): void
    {
        $share = new ConnectionShare;
        $share->forceFill(['connection_profile_id' => $profile->id, 'user_id' => $user->id, 'access' => $level, 'granted_by' => $profile->user_id])->save();
    }

    private function access(): ConnectionAccess
    {
        return app(ConnectionAccess::class);
    }

    public function test_levels(): void
    {
        $owner = User::factory()->role(Role::DatabaseAdministrator)->create();
        $profile = ConnectionProfile::factory()->for($owner)->create();
        $writer = User::factory()->role(Role::Developer)->create();
        $reader = User::factory()->role(Role::Developer)->create();
        $stranger = User::factory()->role(Role::Developer)->create();
        $inactive = User::factory()->role(Role::Developer)->inactive()->create();
        $this->share($profile, $writer, ConnectionAccessLevel::Write);
        $this->share($profile, $reader, ConnectionAccessLevel::Read);
        $this->share($profile, $inactive, ConnectionAccessLevel::Write);

        $this->assertSame(ConnectionAccessLevel::Owner, $this->access()->level($owner, $profile));
        $this->assertSame(ConnectionAccessLevel::Write, $this->access()->level($writer, $profile));
        $this->assertSame(ConnectionAccessLevel::Read, $this->access()->level($reader, $profile));
        $this->assertNull($this->access()->level($stranger, $profile));
        $this->assertNull($this->access()->level($inactive, $profile));

        $this->assertEqualsCanonicalizing(
            [$profile->id],
            $this->access()->accessible($reader)->pluck('id')->all(),
        );
        $this->assertSame([], $this->access()->accessible($stranger)->pluck('id')->all());
        $this->assertSame([], $this->access()->accessible($inactive)->pluck('id')->all());
    }

    /** SQL Server has no read-only session mode, so a read share there runs no SQL (spec §4.3). */
    public function test_a_read_share_on_sql_server_has_no_sql(): void
    {
        $profile = ConnectionProfile::factory()->create(['type' => DatabaseType::SQLServer]);
        $developer = User::factory()->role(Role::Developer)->create();
        $this->share($profile, $developer, ConnectionAccessLevel::Read);

        $this->assertSame([Permission::ViewStructure, Permission::ExportData], $this->access()->permissions($developer, $profile));
        $this->assertFalse(Gate::forUser($developer)->allows(Permission::ExecuteSql->value, $profile));
    }

    public function test_read_share_permissions(): void
    {
        $profile = ConnectionProfile::factory()->create();
        $developer = User::factory()->role(Role::Developer)->create();
        $readOnly = User::factory()->role(Role::ReadOnly)->create();
        $this->share($profile, $developer, ConnectionAccessLevel::Read);
        $this->share($profile, $readOnly, ConnectionAccessLevel::Read);

        $this->assertSame(
            [Permission::ViewStructure, Permission::ExecuteSql, Permission::ExportData],
            $this->access()->permissions($developer, $profile),
        );
        $this->assertSame([Permission::ViewStructure], $this->access()->permissions($readOnly, $profile));
        $this->assertFalse($this->access()->allows($developer, $profile, Permission::ModifyRecords));
    }

    public function test_write_share_never_grants_owner_actions(): void
    {
        $profile = ConnectionProfile::factory()->create();
        $dba = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->share($profile, $dba, ConnectionAccessLevel::Write);

        $permissions = $this->access()->permissions($dba, $profile);
        $this->assertContains(Permission::ModifySchema, $permissions);
        $this->assertContains(Permission::ImportData, $permissions);
        foreach ([Permission::ManageConnections, Permission::BackupDatabases, Permission::RestoreDatabases] as $ownerOnly) {
            $this->assertNotContains($ownerOnly, $permissions, $ownerOnly->value);
        }
    }

    public function test_gate_with_a_connection_uses_the_share(): void
    {
        $developer = User::factory()->role(Role::Developer)->create();
        $own = ConnectionProfile::factory()->for($developer)->create();
        $shared = ConnectionProfile::factory()->create();
        $this->share($shared, $developer, ConnectionAccessLevel::Read);

        $gate = Gate::forUser($developer);
        $this->assertTrue($gate->allows(Permission::ModifyRecords->value, $own));
        $this->assertFalse($gate->allows(Permission::ModifyRecords->value, $shared));
        $this->assertTrue($gate->allows(Permission::ModifyRecords->value));
        $this->assertTrue($gate->allows('use', $shared));
        $this->assertFalse($gate->allows('update', $shared));
    }

    public function test_shares_keep_working_when_the_owner_is_deactivated(): void
    {
        $owner = User::factory()->role(Role::DatabaseAdministrator)->create();
        $profile = ConnectionProfile::factory()->for($owner)->create();
        $reader = User::factory()->role(Role::Developer)->create();
        $this->share($profile, $reader, ConnectionAccessLevel::Read);

        $owner->forceFill(['is_active' => false])->save();

        $this->assertSame(ConnectionAccessLevel::Read, $this->access()->level($reader, $profile));
        $this->assertTrue(Gate::forUser($reader)->allows('use', $profile));
        $this->assertNull($this->access()->level($owner->fresh() ?? $owner, $profile));
    }
}
