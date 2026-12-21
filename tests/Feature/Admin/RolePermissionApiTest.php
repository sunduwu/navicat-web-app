<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RolePermissionApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_super_administrator_edits_the_matrix(): void
    {
        $admin = User::factory()->role(Role::Administrator)->create();
        $super = User::factory()->role(Role::SuperAdministrator)->create();
        $developer = User::factory()->role(Role::Developer)->create();

        $matrix = $this->actingAs($admin)->getJson('/api/admin/roles')->assertOk();
        $matrix->assertJsonPath('matrix.read_only', ['structure.view'])
            ->assertJsonPath('roles.0', ['value' => 'super_admin', 'label' => 'Super Administrator', 'editable' => false])
            ->assertJsonPath('roles.1.editable', true)
            ->assertJsonCount(count(Permission::cases()), 'permissions')
            ->assertJsonPath('canEdit', false);
        $this->actingAs($super)->getJson('/api/admin/roles')->assertJsonPath('canEdit', true);
        $this->actingAs($developer)->getJson('/api/admin/roles')->assertForbidden();

        $this->actingAs($admin)->putJson('/api/admin/roles/developer', ['permissions' => ['structure.view']])->assertForbidden();
        $this->actingAs($super)->putJson('/api/admin/roles/super_admin', ['permissions' => []])->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->actingAs($super)->putJson('/api/admin/roles/developer', ['permissions' => ['nope']])->assertUnprocessable()->assertJsonValidationErrors('permissions.0');
        $this->actingAs($super)->putJson('/api/admin/roles/nobody', ['permissions' => []])->assertNotFound();

        $this->actingAs($super)->putJson('/api/admin/roles/developer', ['permissions' => ['structure.view', 'sql.execute', 'data.export', 'data.import']])
            ->assertOk()->assertJsonPath('added', ['data.import'])->assertJsonPath('removed', ['records.modify']);
        $this->assertTrue($developer->hasPermission(Permission::ImportData));
    }

    public function test_matrix_change_is_audited_with_its_diff(): void
    {
        $super = User::factory()->role(Role::SuperAdministrator)->create();

        $this->actingAs($super)->putJson('/api/admin/roles/read_only', ['permissions' => ['structure.view', 'data.export']])->assertOk();

        $row = AuditLog::query()->where('action', 'role_permissions.changed')->sole();
        $this->assertSame(['role' => 'read_only', 'added' => 'data.export', 'removed' => ''], $row->context);
        $this->assertSame($super->id, $row->user_id);
    }
}
