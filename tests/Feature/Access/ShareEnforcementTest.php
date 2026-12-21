<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\ConnectionAccessLevel;
use App\Enums\ExportStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\ConnectionProfile;
use App\Models\ConnectionShare;
use App\Models\User;
use App\Services\Database\DatabaseConnectionRegistry;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Exports\ExportTestCase;
use Tests\Fixtures\Drivers\FakeDriver;

/**
 * Phase 9A: every connection endpoint follows the user's share, not only their role.
 */
class ShareEnforcementTest extends ExportTestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->profile->forceFill(['user_id' => $this->owner->id])->save();
    }

    private function share(User $user, ConnectionAccessLevel $level, ?ConnectionProfile $profile = null): void
    {
        $profile ??= $this->profile;
        ConnectionShare::query()->updateOrInsert(
            ['connection_profile_id' => $profile->id, 'user_id' => $user->id],
            ['access' => $level->value, 'granted_by' => $profile->user_id, 'created_at' => now(), 'updated_at' => now()],
        );
    }

    private function connect(User $user): void
    {
        $this->app->make(DatabaseConnectionRegistry::class)->markConnected($user->id, $this->profile, '10.11.0-MariaDB', false);
    }

    private function url(string $path): string
    {
        return "/api/connections/{$this->profile->id}/{$path}";
    }

    public function test_read_share_cannot_write_through_any_endpoint(): void
    {
        $this->share($this->user, ConnectionAccessLevel::Read);
        $this->connect($this->user);
        $this->actingAs($this->user);

        $this->postJson($this->url('data/changes'), ['database' => 'shop', 'table' => 'orders', 'changes' => [['type' => 'delete', 'key' => ['id' => 1]]]])->assertForbidden();
        $this->postJson($this->url('schema/table/action'), ['database' => 'shop', 'table' => 'orders', 'action' => 'truncate'])->assertForbidden();
        $this->postJson($this->url('schema/object/action'), ['database' => 'shop', 'kind' => 'view', 'name' => 'v', 'action' => 'drop', 'confirmName' => 'v'])->assertForbidden();
        $this->postJson($this->url('imports'), ['name' => 'a.csv', 'size' => 10, 'format' => 'csv', 'target' => ['database' => 'shop', 'table' => 'orders']])->assertForbidden();
        $this->assertSame([], FakeDriver::$executed);

        $this->postJson($this->url('query'), ['runId' => '6f1c2b8e-1d2a-4c3b-9a8d-0e1f2a3b4c5d', 'sql' => "UPDATE orders SET note = 'x'"]);
        $this->assertTrue(AuditLog::query()->where('action', 'sql.run')->sole()->context['read_only']);
    }

    public function test_write_share_follows_the_role(): void
    {
        $this->share($this->user, ConnectionAccessLevel::Write);
        $this->connect($this->user);
        $status = $this->actingAs($this->user)
            ->postJson($this->url('data/changes'), ['database' => 'shop', 'table' => 'orders', 'changes' => [['type' => 'delete', 'key' => ['id' => 1]]]])
            ->status();
        $this->assertNotSame(403, $status, 'A write share lets a Developer change records.');
        $this->postJson($this->url('query'), ['runId' => '6f1c2b8e-1d2a-4c3b-9a8d-0e1f2a3b4c5e', 'sql' => "UPDATE orders SET note = 'x'"]);
        $this->assertFalse(AuditLog::query()->where('action', 'sql.run')->sole()->context['read_only']);

        $reader = User::factory()->role(Role::ReadOnly)->create();
        $this->share($reader, ConnectionAccessLevel::Write);
        $this->connect($reader);
        $this->actingAs($reader)->getJson("/api/connections/{$this->profile->id}")->assertOk();
        $this->postJson($this->url('data/changes'), ['database' => 'shop', 'table' => 'orders', 'changes' => [['type' => 'delete', 'key' => ['id' => 1]]]])->assertForbidden();
    }

    public function test_finished_export_needs_current_access(): void
    {
        $this->share($this->user, ConnectionAccessLevel::Read);
        $export = $this->export(['status' => ExportStatus::Completed, 'name' => 'orders']);
        $export->forceFill(['file_path' => 'abc.csv', 'expires_at' => now()->addHour()])->save();
        Storage::disk('exports')->put('abc.csv', "id\r\n");

        $this->actingAs($this->user)->get("/api/exports/{$export->id}/download")->assertOk();

        ConnectionShare::query()->where('user_id', $this->user->id)->delete();
        $this->get("/api/exports/{$export->id}/download")->assertForbidden();
    }

    public function test_saved_query_on_a_shared_connection(): void
    {
        $this->share($this->user, ConnectionAccessLevel::Read);
        $this->actingAs($this->user)
            ->postJson('/api/saved-queries', ['name' => 'Orders', 'sql' => 'SELECT 1', 'connectionId' => $this->profile->id])
            ->assertCreated();

        $stranger = User::factory()->role(Role::Developer)->create();
        $this->actingAs($stranger)
            ->postJson('/api/saved-queries', ['name' => 'Orders', 'sql' => 'SELECT 1', 'connectionId' => $this->profile->id])
            ->assertUnprocessable()->assertJsonValidationErrors('connectionId');
    }

    public function test_presenter_reports_access_and_effective_permissions(): void
    {
        $this->profile->forceFill(['folder' => 'Owner private folder'])->save();
        $this->share($this->user, ConnectionAccessLevel::Read);

        $shared = $this->actingAs($this->user)->getJson('/api/connections')->assertOk()->json('data.0');
        $this->assertSame('read', $shared['access']);
        $this->assertSame($this->owner->name, $shared['ownerName']);
        $this->assertNull($shared['folder']);
        $this->assertSame(['structure.view', 'sql.execute', 'data.export'], $shared['permissions']);

        $own = $this->actingAs($this->owner)->getJson('/api/connections')->assertOk()->json('data.0');
        $this->assertSame(['owner', null, 'Owner private folder'], [$own['access'], $own['ownerName'], $own['folder']]);
        $this->assertContains('connections.manage', $own['permissions']);
    }
}
