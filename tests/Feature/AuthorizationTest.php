<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class AuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_users_default_to_read_only(): void
    {
        $user = User::query()->create([
            'name' => 'New',
            'email' => 'new@example.com',
            'password' => 'password',
        ]);

        $this->assertSame(Role::ReadOnly, $user->fresh()?->role);
    }

    public function test_role_cannot_be_mass_assigned(): void
    {
        // Strict models (non-production) throw; production silently discards the attribute.
        $this->expectException(MassAssignmentException::class);

        new User(['name' => 'x', 'email' => 'x@example.com', 'password' => 'p', 'role' => 'super_admin']);
    }

    public function test_role_is_discarded_when_models_are_not_strict(): void
    {
        Model::preventSilentlyDiscardingAttributes(false);

        try {
            $user = new User(['name' => 'x', 'email' => 'x@example.com', 'password' => 'p', 'role' => 'super_admin']);
            $this->assertSame(Role::ReadOnly, $user->role);
        } finally {
            Model::preventSilentlyDiscardingAttributes(true);
        }
    }

    public function test_gates_follow_role_permissions(): void
    {
        $readOnly = User::factory()->create();
        $developer = User::factory()->role(Role::Developer)->create();
        $superAdmin = User::factory()->role(Role::SuperAdministrator)->create();

        $this->assertTrue(Gate::forUser($readOnly)->allows(Permission::ViewStructure->value));
        $this->assertFalse(Gate::forUser($readOnly)->allows(Permission::ExecuteSql->value));
        $this->assertFalse(Gate::forUser($readOnly)->allows(Permission::ModifySchema->value));

        $this->assertTrue(Gate::forUser($developer)->allows(Permission::ExecuteSql->value));
        $this->assertFalse(Gate::forUser($developer)->allows(Permission::ModifySchema->value));
        $this->assertFalse(Gate::forUser($developer)->allows(Permission::ManageUsers->value));

        foreach (Permission::cases() as $permission) {
            $this->assertTrue(Gate::forUser($superAdmin)->allows($permission->value), $permission->value);
        }
    }

    public function test_inactive_users_are_denied_everything(): void
    {
        $user = User::factory()->role(Role::SuperAdministrator)->inactive()->create();

        foreach (Permission::cases() as $permission) {
            $this->assertFalse(Gate::forUser($user)->allows($permission->value), $permission->value);
        }
    }
}
