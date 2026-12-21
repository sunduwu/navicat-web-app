<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Access\RolePermissions;
use App\Services\Database\DatabaseConnectionRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Phase 9A: administrators manage accounts in the app, without escalation.
 */
class UserAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private const TEMPORARY = 'Temp-pass-123';

    private User $super;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->super = User::factory()->role(Role::SuperAdministrator)->create();
        $this->admin = User::factory()->role(Role::Administrator)->create();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function newUser(array $overrides = []): array
    {
        return $overrides + ['name' => 'Dana Dev', 'email' => 'dana@example.com', 'role' => 'developer', 'password' => self::TEMPORARY, 'password_confirmation' => self::TEMPORARY];
    }

    public function test_users_manage_is_required(): void
    {
        $developer = User::factory()->role(Role::Developer)->create();
        $this->actingAs($developer)->getJson('/api/admin/users')->assertForbidden();
        $this->actingAs($developer)->postJson('/api/admin/users', $this->newUser())->assertForbidden();
        $this->actingAs($this->admin)->getJson('/api/admin/users')->assertOk()->assertJsonFragment(['email' => $developer->email]);
    }

    public function test_create_defaults_and_audits(): void
    {
        $id = $this->actingAs($this->admin)->postJson('/api/admin/users', $this->newUser(['role' => null]))
            ->assertCreated()
            ->assertJsonPath('data.role', 'read_only')
            ->assertJsonPath('data.mustChangePassword', true)
            ->json('data.id');

        $user = User::query()->findOrFail((int) $id);
        $this->assertTrue(Hash::check(self::TEMPORARY, $user->password));
        $this->assertTrue($user->is_active);
        $this->assertSame('user.created', AuditLog::query()->latest('id')->value('action'));
        $this->assertStringNotContainsString(self::TEMPORARY, (string) json_encode(AuditLog::query()->get()->toArray()));

        $this->postJson('/api/admin/users', $this->newUser())->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_administrators_cannot_escalate(): void
    {
        // The Administrator role loses schema.modify; DBA keeps it.
        $adminPermissions = array_values(array_filter(Role::Administrator->defaultPermissions(), static fn (Permission $p): bool => $p !== Permission::ModifySchema));
        app(RolePermissions::class)->set(Role::Administrator, $adminPermissions);
        $dba = User::factory()->role(Role::DatabaseAdministrator)->create();
        $developer = User::factory()->role(Role::Developer)->create();
        $this->actingAs($this->admin);

        $this->postJson('/api/admin/users', $this->newUser(['role' => 'dba']))
            ->assertUnprocessable()->assertJsonValidationErrors(['role' => 'That role has permissions you do not have.']);
        $this->putJson("/api/admin/users/{$developer->id}", ['name' => $developer->name, 'email' => $developer->email, 'role' => 'dba'])
            ->assertUnprocessable()->assertJsonValidationErrors(['role' => 'That role has permissions you do not have.']);
        $this->putJson("/api/admin/users/{$dba->id}", ['name' => 'X', 'email' => $dba->email, 'role' => 'developer'])
            ->assertUnprocessable()->assertJsonValidationErrors(['user' => 'That role has permissions you do not have.']);
        $this->postJson("/api/admin/users/{$dba->id}/password", ['password' => self::TEMPORARY, 'password_confirmation' => self::TEMPORARY])
            ->assertUnprocessable()->assertJsonValidationErrors('user');
        $this->postJson("/api/admin/users/{$dba->id}/deactivate")->assertUnprocessable()->assertJsonValidationErrors('user');
        $this->assertSame(['admin', 'developer', 'read_only'], $this->getJson('/api/admin/roles/assignable')->assertOk()->json('data.*.value'));

        // Super Administrators are touched only by Super Administrators.
        $this->postJson("/api/admin/users/{$this->super->id}/deactivate")
            ->assertUnprocessable()->assertJsonValidationErrors(['user' => 'Only a Super Administrator can manage Super Administrators.']);
        $this->postJson('/api/admin/users', $this->newUser(['role' => 'super_admin']))
            ->assertUnprocessable()->assertJsonValidationErrors(['role' => 'Only a Super Administrator can manage Super Administrators.']);

        // Nobody changes their own role or deactivates themselves.
        $this->putJson("/api/admin/users/{$this->admin->id}", ['name' => 'Me', 'email' => $this->admin->email, 'role' => 'read_only'])
            ->assertUnprocessable()->assertJsonValidationErrors(['role' => 'You cannot change your own role or deactivate yourself.']);
        $this->postJson("/api/admin/users/{$this->admin->id}/deactivate")
            ->assertUnprocessable()->assertJsonValidationErrors(['user' => 'You cannot change your own role or deactivate yourself.']);

        // The last active Super Administrator stays.
        $this->actingAs($this->super);
        $this->putJson("/api/admin/users/{$this->super->id}", ['name' => 'S', 'email' => $this->super->email, 'role' => 'admin'])->assertUnprocessable();
        $other = User::factory()->role(Role::SuperAdministrator)->inactive()->create();
        $this->putJson("/api/admin/users/{$other->id}", ['name' => 'S2', 'email' => $other->email, 'role' => 'admin'])->assertOk();
        $second = User::factory()->role(Role::SuperAdministrator)->create();
        $this->postJson("/api/admin/users/{$second->id}/deactivate")->assertOk();
        $this->actingAs($second->refresh());
        $this->assertSame(Role::SuperAdministrator, $this->super->refresh()->role);
        $this->assertTrue($this->super->is_active);

        // Developer → DBA by an admin who holds everything a DBA has is fine once restored.
        app(RolePermissions::class)->set(Role::Administrator, Role::Administrator->defaultPermissions());
        $this->actingAs($this->admin)->putJson("/api/admin/users/{$developer->id}", ['name' => $developer->name, 'email' => $developer->email, 'role' => 'dba'])
            ->assertOk()->assertJsonPath('data.role', 'dba');
        $this->assertSame('user.role_changed', AuditLog::query()->latest('id')->value('action'));
    }

    public function test_the_last_super_administrator_cannot_be_deactivated(): void
    {
        $this->actingAs($this->super);
        $this->postJson("/api/admin/users/{$this->super->id}/deactivate")->assertUnprocessable();

        // Only one active Super Administrator: demoting them through another one is refused too.
        $other = User::factory()->role(Role::SuperAdministrator)->create();
        $this->postJson("/api/admin/users/{$other->id}/deactivate")->assertOk();
        $this->actingAs($this->super)->putJson("/api/admin/users/{$other->id}/reactivate")->assertMethodNotAllowed();
        $this->postJson("/api/admin/users/{$other->id}/reactivate")->assertOk()->assertJsonPath('data.active', true);
    }

    public function test_deactivation_ends_sessions(): void
    {
        $developer = User::factory()->role(Role::Developer)->create();
        $profile = ConnectionProfile::factory()->for($developer)->create();
        DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $developer->id, 'payload' => '', 'last_activity' => time()]);
        $registry = $this->app->make(DatabaseConnectionRegistry::class);
        $registry->markConnected($developer->id, $profile, '1', false);

        $this->actingAs($this->admin)->postJson("/api/admin/users/{$developer->id}/deactivate")->assertOk()->assertJsonPath('data.active', false);

        $this->assertSame(0, DB::table('sessions')->where('user_id', $developer->id)->count());
        $this->assertFalse($registry->isConnected($developer->id, $profile));
        $this->assertSame('user.deactivated', AuditLog::query()->latest('id')->value('action'));
        $this->actingAs($developer->refresh())->getJson('/api/connections')->assertUnauthorized();
    }

    public function test_new_and_reset_users_must_change_their_password(): void
    {
        $id = $this->actingAs($this->admin)->postJson('/api/admin/users', $this->newUser())->assertCreated()->json('data.id');
        $user = User::query()->findOrFail((int) $id);
        // A new session per user: the session guard pins the signed-in user's password hash.
        $this->flushSession();

        $this->actingAs($user)->getJson('/api/connections')->assertStatus(409)->assertJsonPath('error.code', 'password_change_required');
        $this->get('/')->assertOk()->assertInertia(fn ($page) => $page
            ->where('auth.user.mustChangePassword', true)
            ->where('auth.user.passwordResetByAdmin', false)
            ->where('connections', []));

        $this->put('/settings/password', ['current_password' => self::TEMPORARY, 'password' => 'Own-pass-456', 'password_confirmation' => 'Own-pass-456'])->assertRedirect();
        $this->actingAs($user->refresh())->getJson('/api/connections')->assertOk();

        // A reset by an administrator: must change again, told it was a reset; sessions end.
        DB::table('sessions')->insert(['id' => 'xyz', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        $this->flushSession();
        $this->actingAs($this->admin)->postJson("/api/admin/users/{$user->id}/password", ['password' => self::TEMPORARY, 'password_confirmation' => self::TEMPORARY])->assertOk();
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame('user.password_reset', AuditLog::query()->latest('id')->value('action'));
        $this->flushSession();
        $this->actingAs($user->refresh())->get('/')->assertInertia(fn ($page) => $page
            ->where('auth.user.mustChangePassword', true)
            ->where('auth.user.passwordResetByAdmin', true));
    }
}
