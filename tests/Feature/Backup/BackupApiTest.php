<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Enums\Backup\BackupStatus;
use App\Enums\ConnectionAccessLevel;
use App\Enums\Role;
use App\Models\BackupSchedule;
use App\Models\ConnectionProfile;
use App\Models\ConnectionShare;
use App\Models\DatabaseBackup;
use App\Models\DatabaseRestore;
use App\Models\User;
use App\Services\Backup\BackupStorage;
use Illuminate\Support\Facades\Queue;

class BackupApiTest extends BackupTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function completed(array $attributes = []): DatabaseBackup
    {
        $backup = $this->backup($attributes + ['status' => BackupStatus::Completed, 'finished_at' => '2026-12-21 14:05:00']);
        $storage = $this->app->make(BackupStorage::class);
        file_put_contents($storage->begin($backup, 'sql.gz'), 'the dump');
        $storage->commit($backup);
        $backup->save();

        return $backup->refresh();
    }

    public function test_backup_endpoints_need_permission_and_hide_other_users_rows(): void
    {
        $this->actingAs($this->user)
            ->postJson("/api/connections/{$this->profile->id}/backups", ['database' => 'shop', 'tables' => [['name' => 'orders']], 'content' => 'both'])
            ->assertCreated()
            ->assertJsonPath('data.database', 'shop')
            ->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.tables.0.name', 'orders');

        // A share may use the connection, but never back it up.
        $shared = User::factory()->role(Role::DatabaseAdministrator)->create();
        (new ConnectionShare)->forceFill(['connection_profile_id' => $this->profile->id, 'user_id' => $shared->id, 'access' => ConnectionAccessLevel::Write, 'granted_by' => $this->user->id])->save();
        $this->actingAs($shared)->postJson("/api/connections/{$this->profile->id}/backups", ['database' => 'shop', 'content' => 'both'])->assertForbidden();

        // Another owner's backup does not exist for this user.
        $other = User::factory()->role(Role::DatabaseAdministrator)->create();
        $mine = $this->completed(['database' => 'crm']);
        $this->actingAs($other)->getJson('/api/backups')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($other)->getJson("/api/backups/{$mine->id}/download")->assertNotFound();
        $this->actingAs($other)->deleteJson("/api/backups/{$mine->id}")->assertNotFound();
        $this->actingAs($shared)->getJson('/api/backups')->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($this->user)->getJson('/api/backups?connection='.$this->profile->id)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('worker.status', 'offline');
        $this->actingAs($this->user)->getJson('/api/backups?database=crm')->assertJsonCount(1, 'data');
    }

    public function test_download_streams_and_audits_and_refuses_a_damaged_file(): void
    {
        $backup = $this->completed();

        $response = $this->actingAs($this->user)->get("/api/backups/{$backup->id}/download");
        $response->assertOk();
        $this->assertSame('the dump', $response->streamedContent());
        $this->assertStringContainsString('shop_20261221_1405.sql.gz', (string) $response->headers->get('Content-Disposition'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.downloaded']);

        file_put_contents($this->app->make(BackupStorage::class)->path($backup), 'changed');
        $this->actingAs($this->user)->getJson("/api/backups/{$backup->id}/download")
            ->assertStatus(409)
            ->assertJsonPath('error.message', 'This backup file is damaged or missing.');
    }

    public function test_presented_backup_has_no_file_path_or_secret(): void
    {
        $this->profile->forceFill(['password' => 'S3cret-db-pass'])->save();
        $backup = $this->completed();

        $json = $this->actingAs($this->user)->getJson('/api/backups')->assertOk()->json('data.0');

        $this->assertSame($backup->id, $json['id']);
        $this->assertSame(['id' => $this->profile->id, 'name' => $this->profile->name], $json['connection']);
        $this->assertTrue($json['canDownload']);
        $this->assertTrue($json['canDelete']);
        $this->assertTrue($json['canRestore']);
        $text = json_encode($json);
        foreach (['file_path', 'filePath', 'checksum', $backup->id.'.sql.gz', 'S3cret-db-pass', 'password', storage_path()] as $hidden) {
            $this->assertStringNotContainsString(str_replace('\\', '\\\\', $hidden), (string) $text, $hidden);
        }
    }

    public function test_restore_validation_errors_are_field_errors(): void
    {
        $backup = $this->completed();

        $this->actingAs($this->user)->postJson("/api/backups/{$backup->id}/restore", ['connection' => $this->profile->id, 'mode' => 'original', 'database' => 'shop', 'confirmation' => 'SHOP', 'keep_owners' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['confirmation' => 'Type the database name exactly to confirm.']);
        $this->actingAs($this->user)->postJson("/api/backups/{$backup->id}/restore", ['connection' => $this->profile->id, 'mode' => 'sideways', 'database' => 'x'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mode', 'keep_owners']);

        $created = $this->actingAs($this->user)->postJson("/api/backups/{$backup->id}/restore", ['connection' => $this->profile->id, 'mode' => 'new', 'database' => 'shop_restored_20261222_1000', 'keep_owners' => true])
            ->assertCreated()
            ->assertJsonPath('data.targetDatabase', 'shop_restored_20261222_1000')
            ->assertJsonPath('data.status', 'queued')
            ->json('data.id');

        $this->actingAs($this->user)->getJson('/api/restores')->assertOk()->assertJsonPath('data.0.id', $created);
        $this->actingAs($this->user)->postJson("/api/restores/{$created}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

        // Someone else's restore does not exist for this user, nor a connection they cannot see.
        $other = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->actingAs($other)->postJson("/api/restores/{$created}/cancel")->assertNotFound();
        $theirs = ConnectionProfile::factory()->for($other)->create();
        $this->actingAs($this->user)->postJson("/api/backups/{$backup->id}/restore", ['connection' => $theirs->id, 'mode' => 'new', 'database' => 'x1', 'keep_owners' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['connection']);
        $this->assertSame(1, DatabaseRestore::query()->count());
    }

    public function test_schedule_crud_and_delete_with_backups(): void
    {
        $id = $this->actingAs($this->user)->postJson("/api/connections/{$this->profile->id}/backup-schedules", [
            'database' => 'shop', 'content' => 'both', 'frequency' => 'weekly', 'weekday' => 7, 'time' => '03:00', 'keep_last' => 4,
        ])->assertCreated()->assertJsonPath('data.frequency', 'weekly')->assertJsonPath('data.keepLast', 4)->json('data.id');

        $this->actingAs($this->user)->getJson('/api/backup-schedules?connection='.$this->profile->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.weekday', 7);
        $this->actingAs($this->user)->putJson("/api/backup-schedules/{$id}", ['enabled' => false, 'keep_days' => 14])
            ->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.keepDays', 14)->assertJsonPath('data.keepLast', 4);
        $this->actingAs($this->user)->putJson("/api/backup-schedules/{$id}", ['time' => '3pm'])->assertUnprocessable()->assertJsonValidationErrors(['time']);

        $other = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->actingAs($other)->putJson("/api/backup-schedules/{$id}", ['enabled' => true])->assertNotFound();

        $backup = $this->completed(['schedule_id' => $id]);
        $this->actingAs($this->user)->deleteJson("/api/backup-schedules/{$id}?delete_backups=1")->assertNoContent();
        $this->assertModelMissing($backup);
        $this->assertSame(0, BackupSchedule::query()->count());
    }

    public function test_backup_throttle(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($this->user)->postJson("/api/connections/{$this->profile->id}/backups", ['database' => 'nope', 'content' => 'both'])->assertUnprocessable();
        }

        $this->actingAs($this->user)->postJson("/api/connections/{$this->profile->id}/backups", ['database' => 'nope', 'content' => 'both'])->assertStatus(429);
    }

    public function test_deleting_a_running_backup_is_refused_and_a_finished_one_goes(): void
    {
        $running = $this->backup(['status' => BackupStatus::Running]);
        $this->actingAs($this->user)->deleteJson("/api/backups/{$running->id}")->assertStatus(409);
        $this->actingAs($this->user)->postJson("/api/backups/{$running->id}/cancel")->assertOk();

        $done = $this->completed(['database' => 'crm']);
        $this->actingAs($this->user)->deleteJson("/api/backups/{$done->id}")->assertNoContent();
        $this->assertModelMissing($done);
        $this->assertSame([], array_values(array_filter($this->files(), static fn (string $file): bool => str_starts_with($file, $done->id))));
    }
}
