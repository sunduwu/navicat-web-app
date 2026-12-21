<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\ConnectionProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AuditLogApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $context
     */
    private function entry(string $action, ?User $user, string $when, ?int $connection = null, array $context = []): void
    {
        $row = new AuditLog;
        $row->forceFill(['action' => $action, 'user_id' => $user?->id, 'occurred_at' => $when, 'connection_profile_id' => $connection, 'ip' => '10.0.0.1', 'context' => $context])->save();
    }

    public function test_audit_filters_and_pagination(): void
    {
        $admin = User::factory()->role(Role::Administrator)->create(['name' => 'Ada']);
        $other = User::factory()->create();
        $profile = ConnectionProfile::factory()->create(['name' => 'Production']);
        $this->entry('connection.connected', $other, '2026-12-01 10:00:00', $profile->id, ['server' => 'x']);
        $this->entry('connection.updated', $admin, '2026-12-05 10:00:00', $profile->id);
        $this->entry('sql.run', $admin, '2026-12-10 10:00:00', $profile->id, ['statements' => 2]);
        for ($i = 0; $i < 55; $i++) {
            $this->entry('auth.login', $admin, '2026-11-01 08:00:00');
        }
        $this->actingAs($admin);

        $first = $this->getJson('/api/admin/audit')->assertOk();
        $first->assertJsonCount(50, 'data')->assertJsonPath('meta.total', 58)->assertJsonPath('meta.lastPage', 2)->assertJsonPath('meta.page', 1);
        $first->assertJsonPath('data.0.action', 'sql.run')
            ->assertJsonPath('data.0.user', ['id' => $admin->id, 'name' => 'Ada'])
            ->assertJsonPath('data.0.connection', ['id' => $profile->id, 'name' => 'Production'])
            ->assertJsonPath('data.0.context', ['statements' => 2]);
        $this->getJson('/api/admin/audit?page=2')->assertJsonCount(8, 'data');

        $this->getJson('/api/admin/audit?action=connection.')->assertJsonCount(2, 'data');
        $this->getJson("/api/admin/audit?user={$other->id}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.action', 'connection.connected');
        $this->getJson("/api/admin/audit?connection={$profile->id}")->assertJsonCount(3, 'data');
        $this->getJson('/api/admin/audit?from=2026-12-02&to=2026-12-06')->assertJsonCount(1, 'data')->assertJsonPath('data.0.action', 'connection.updated');
        $this->getJson('/api/admin/audit?from=yesterday-ish')->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->getJson('/api/admin/audit?action=a%25')->assertJsonCount(0, 'data');
    }

    public function test_audit_needs_audit_view(): void
    {
        $this->actingAs(User::factory()->role(Role::Developer)->create())->getJson('/api/admin/audit')->assertForbidden();
        $this->actingAs(User::factory()->role(Role::DatabaseAdministrator)->create())->getJson('/api/admin/audit')->assertForbidden();
        $this->actingAs(User::factory()->role(Role::SuperAdministrator)->create())->getJson('/api/admin/audit')->assertOk();
    }

    public function test_audit_has_no_update_or_delete_route(): void
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/admin/audit')) {
                $this->assertSame(['GET', 'HEAD'], $route->methods(), $route->uri());
            }
        }
        $super = User::factory()->role(Role::SuperAdministrator)->create();
        $this->actingAs($super)->deleteJson('/api/admin/audit')->assertMethodNotAllowed();
    }
}
