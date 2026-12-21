<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\ConnectionAccessLevel;
use App\Enums\Role;
use App\Models\ConnectionProfile;
use App\Models\ConnectionShare;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConnectionBindingTest extends TestCase
{
    use RefreshDatabase;

    private ConnectionProfile $profile;

    private User $shared;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->profile = ConnectionProfile::factory()->for($owner)->withPassword('S3cretDbPassw0rd')->create();
        $this->shared = User::factory()->role(Role::DatabaseAdministrator)->create();
        $share = new ConnectionShare;
        $share->forceFill(['connection_profile_id' => $this->profile->id, 'user_id' => $this->shared->id, 'access' => ConnectionAccessLevel::Write, 'granted_by' => $owner->id])->save();
    }

    public function test_the_binding_resolves_shared_connections_and_404s_others(): void
    {
        $this->actingAs($this->shared)->getJson("/api/connections/{$this->profile->id}")->assertOk();

        $stranger = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->actingAs($stranger)->getJson("/api/connections/{$this->profile->id}")->assertNotFound();
    }

    public function test_shared_users_cannot_update_duplicate_delete_or_share(): void
    {
        $id = $this->profile->id;
        $this->actingAs($this->shared);

        $this->putJson("/api/connections/{$id}", ['name' => 'Taken over'])->assertForbidden();
        $this->postJson("/api/connections/{$id}/duplicate")->assertForbidden();
        $this->deleteJson("/api/connections/{$id}")->assertForbidden();
        $this->deleteJson("/api/connections/{$id}/ssh-host-key")->assertForbidden();
        $this->assertFalse($this->shared->can('share', $this->profile));
        $this->assertSame($this->profile->name, $this->profile->fresh()?->name);
    }
}
