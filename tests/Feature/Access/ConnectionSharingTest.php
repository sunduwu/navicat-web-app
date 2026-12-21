<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\ExportStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\ConnectionProfile;
use App\Models\ConnectionShare;
use App\Models\User;
use App\Services\Database\DatabaseConnectionRegistry;
use App\Services\Export\ExportRunner;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Exports\ExportTestCase;
use Tests\Fixtures\Tls\TestCertificates;

/**
 * Phase 9A: the owner shares a connection with chosen users, read-only or read-write.
 */
class ConnectionSharingTest extends ExportTestCase
{
    private const SECRET = 'S3cretDbPassw0rd';

    private const SSH_SECRET = 'ssh-Pa55word';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->role(Role::DatabaseAdministrator)->create(['name' => 'Olive Owner']);
        $this->profile->forceFill(['user_id' => $this->owner->id])->save();
    }

    private function sharesUrl(?User $user = null): string
    {
        return "/api/connections/{$this->profile->id}/shares".($user === null ? '' : "/{$user->id}");
    }

    public function test_owner_shares_with_active_users_only(): void
    {
        $this->actingAs($this->owner);

        $this->putJson($this->sharesUrl($this->user), ['access' => 'read'])->assertOk()->assertJsonPath('data.access', 'read');
        $this->putJson($this->sharesUrl($this->owner), ['access' => 'read'])->assertUnprocessable()->assertJsonValidationErrors('user');
        $inactive = User::factory()->inactive()->create();
        $this->putJson($this->sharesUrl($inactive), ['access' => 'write'])->assertUnprocessable()->assertJsonValidationErrors('user');
        $this->putJson("/api/connections/{$this->profile->id}/shares/999999", ['access' => 'write'])->assertUnprocessable()->assertJsonValidationErrors('user');
        $this->putJson($this->sharesUrl($this->user), ['access' => 'owner'])->assertUnprocessable()->assertJsonValidationErrors('access');

        $this->getJson($this->sharesUrl())->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.userId', $this->user->id)
            ->assertJsonPath('data.0.access', 'read');

        $candidates = $this->getJson("/api/connections/{$this->profile->id}/share-candidates?q=")->assertOk()->json('data');
        $ids = array_column($candidates, 'id');
        $this->assertContains($this->user->id, $ids);
        $this->assertNotContains($this->owner->id, $ids);
        $this->assertNotContains($inactive->id, $ids);

        // A shared user cannot share further; nor can someone without connections.manage.
        $other = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->actingAs($this->user)->putJson($this->sharesUrl($other), ['access' => 'read'])->assertForbidden();
        $this->actingAs($this->user)->getJson($this->sharesUrl())->assertForbidden();
    }

    public function test_revoking_a_share_ends_access_and_queued_work(): void
    {
        $this->actingAs($this->owner)->putJson($this->sharesUrl($this->user), ['access' => 'write'])->assertOk();
        $registry = $this->app->make(DatabaseConnectionRegistry::class);
        $registry->markConnected($this->user->id, $this->profile, '10.11', false);
        $export = $this->export(['status' => ExportStatus::Queued]);

        $this->actingAs($this->owner)->deleteJson($this->sharesUrl($this->user))->assertNoContent();

        $this->assertFalse($registry->isConnected($this->user->id, $this->profile));
        $this->actingAs($this->user)->getJson("/api/connections/{$this->profile->id}")->assertNotFound();
        $this->app->make(ExportRunner::class)->run($export->id);
        $this->assertSame([ExportStatus::Failed, 'access_revoked'], [$export->refresh()->status, $export->error_code]);
    }

    public function test_lowering_to_read_takes_effect_on_the_next_request(): void
    {
        $this->actingAs($this->owner)->putJson($this->sharesUrl($this->user), ['access' => 'write'])->assertOk();
        $registry = $this->app->make(DatabaseConnectionRegistry::class);
        $registry->markConnected($this->user->id, $this->profile, '10.11', false);

        $this->actingAs($this->owner)->putJson($this->sharesUrl($this->user), ['access' => 'read'])->assertOk();

        $this->assertFalse($registry->isConnected($this->user->id, $this->profile), 'a lowered share reconnects with the new level');
        $this->actingAs($this->user)->getJson("/api/connections/{$this->profile->id}")->assertOk()
            ->assertJsonPath('data.access', 'read')
            ->assertJsonPath('data.permissions', ['structure.view', 'sql.execute', 'data.export']);
    }

    public function test_shared_users_never_receive_secrets(): void
    {
        $pem = TestCertificates::ca()['key'];
        $this->profile->setPassword(self::SECRET);
        $this->profile->forceFill([
            'ssh_enabled' => true, 'ssh_host' => 'bastion.example.com', 'ssh_username' => 'tunnel', 'ssh_auth' => 'key',
            'ssh_private_key' => $pem, 'ssh_passphrase' => 'key-phrase-777', 'ssh_password' => self::SSH_SECRET,
        ])->save();
        $this->actingAs($this->owner)->putJson($this->sharesUrl($this->user), ['access' => 'write'])->assertOk();

        $this->actingAs($this->user);
        $bodies = [
            $this->getJson('/api/connections')->assertOk()->getContent(),
            $this->getJson("/api/connections/{$this->profile->id}")->assertOk()->getContent(),
            $this->postJson("/api/connections/{$this->profile->id}/duplicate")->assertForbidden()->getContent(),
            $this->get('/')->assertOk()->getContent(),
        ];

        $haystack = implode("\n", array_map('strval', $bodies)).json_encode(AuditLog::query()->get()->toArray());
        foreach ([self::SECRET, self::SSH_SECRET, 'key-phrase-777', 'PRIVATE KEY'] as $secret) {
            $this->assertStringNotContainsString($secret, $haystack);
        }
        $this->assertSame(0, ConnectionProfile::query()->where('user_id', $this->user->id)->count(), 'no duplicate was made');
    }

    public function test_audit_rows_for_sharing(): void
    {
        $this->actingAs($this->owner);
        $this->putJson($this->sharesUrl($this->user), ['access' => 'read'])->assertOk();
        $this->putJson($this->sharesUrl($this->user), ['access' => 'read'])->assertOk();
        $this->putJson($this->sharesUrl($this->user), ['access' => 'write'])->assertOk();
        $this->deleteJson($this->sharesUrl($this->user))->assertNoContent();
        $this->deleteJson($this->sharesUrl($this->user))->assertNoContent();

        $rows = AuditLog::query()->where('action', 'like', 'connection.share%')->orderBy('id')->get();
        $this->assertSame(['connection.shared', 'connection.share_changed', 'connection.share_revoked'], $rows->pluck('action')->all(), 'no-ops are not audited');
        foreach ($rows as $row) {
            $this->assertSame([$this->owner->id, $this->profile->id, 'user', $this->user->id], [$row->user_id, $row->connection_profile_id, $row->subject_type, $row->subject_id]);
        }
        $this->assertSame(['access' => 'write', 'previous' => 'read'], $rows[1]->context);
        $this->assertSame(0, DB::table('connection_shares')->count());
        $this->assertSame(0, ConnectionShare::query()->count());
    }
}
