<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\ConnectionProfile;
use App\Models\ConnectionShare;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 9A: administrators see other users' connections and their shares (no secrets),
 * change or revoke shares and transfer ownership; they cannot open or connect to them.
 */
class UserConnectionsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'S3cretDbPassw0rd';

    private User $admin;

    private User $owner;

    private User $reader;

    private ConnectionProfile $profile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->role(Role::Administrator)->create();
        $this->owner = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->reader = User::factory()->role(Role::Developer)->create();
        $this->profile = ConnectionProfile::factory()->for($this->owner)->withPassword(self::SECRET)->create(['name' => 'Production']);
        ConnectionShare::query()->insert(['connection_profile_id' => $this->profile->id, 'user_id' => $this->reader->id, 'access' => 'write', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function base(): string
    {
        return "/api/admin/users/{$this->owner->id}/connections";
    }

    public function test_admin_sees_other_users_connections_without_secrets_and_cannot_connect(): void
    {
        $this->actingAs($this->admin);
        $response = $this->getJson($this->base())->assertOk()
            ->assertJsonPath('data.0.name', 'Production')
            ->assertJsonPath('data.0.shares.0.userId', $this->reader->id)
            ->assertJsonPath('data.0.shares.0.access', 'write');
        $this->assertStringNotContainsString(self::SECRET, (string) $response->getContent());

        $this->getJson("/api/connections/{$this->profile->id}")->assertNotFound();
        $this->postJson("/api/connections/{$this->profile->id}/connect")->assertNotFound();
    }

    public function test_admin_changes_and_revokes_shares_but_never_creates_or_raises_their_own(): void
    {
        $this->actingAs($this->admin);
        $this->putJson("{$this->base()}/{$this->profile->id}/shares/{$this->reader->id}", ['access' => 'read'])->assertOk()->assertJsonPath('data.access', 'read');
        $this->putJson("{$this->base()}/{$this->profile->id}/shares/{$this->admin->id}", ['access' => 'write'])->assertUnprocessable()->assertJsonValidationErrors('user');
        $stranger = User::factory()->role(Role::Developer)->create();
        $this->putJson("{$this->base()}/{$this->profile->id}/shares/{$stranger->id}", ['access' => 'read'])->assertUnprocessable()->assertJsonValidationErrors('user');
        $this->deleteJson("{$this->base()}/{$this->profile->id}/shares/{$this->reader->id}")->assertNoContent();
        $this->assertSame(0, ConnectionShare::query()->count());

        // The connection must belong to the user in the URL.
        $other = ConnectionProfile::factory()->create();
        $this->deleteJson("{$this->base()}/{$other->id}/shares/{$this->reader->id}")->assertNotFound();
    }

    public function test_transfer_never_goes_to_the_actor_and_requires_connections_manage(): void
    {
        $this->actingAs($this->admin);
        $url = "{$this->base()}/{$this->profile->id}/transfer";

        $this->postJson($url, ['to' => $this->admin->id])->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->postJson($url, ['to' => $this->reader->id])->assertUnprocessable()->assertJsonValidationErrors(['to' => 'The new owner needs the “Manage connections” permission.']);

        $newOwner = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->postJson($url, ['to' => $newOwner->id])->assertOk();
        $this->assertSame($newOwner->id, $this->profile->refresh()->user_id);
        $this->assertSame(1, ConnectionShare::query()->where('user_id', $this->reader->id)->count(), 'shares stay');
        $this->assertSame('connection.ownership_transferred', AuditLog::query()->latest('id')->value('action'));
        $this->getJson("/api/connections/{$this->profile->id}")->assertNotFound();
    }

    public function test_the_subset_rule_applies_to_the_owner(): void
    {
        $super = User::factory()->role(Role::SuperAdministrator)->create();
        $superProfile = ConnectionProfile::factory()->for($super)->create();

        $this->actingAs($this->admin)->getJson("/api/admin/users/{$super->id}/connections")
            ->assertUnprocessable()->assertJsonValidationErrors('user');
        $this->postJson("/api/admin/users/{$super->id}/connections/{$superProfile->id}/transfer", ['to' => $this->owner->id])
            ->assertUnprocessable();
    }
}
