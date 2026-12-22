<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Data\Database\Monitor\ServerStatus;
use App\Data\Database\Monitor\ServerValue;
use App\Data\Database\Monitor\VariableList;
use App\Enums\Backup\BackupContent;
use App\Enums\Backup\BackupKind;
use App\Enums\Backup\BackupStatus;
use App\Enums\Backup\RestoreMode;
use App\Enums\Backup\RestoreStatus;
use App\Enums\ConnectionAccessLevel;
use App\Enums\DatabaseType;
use App\Enums\ExportStatus;
use App\Enums\ImportStatus;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\ConnectionProfile;
use App\Models\ConnectionShare;
use App\Models\DatabaseBackup;
use App\Models\DatabaseRestore;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\User;
use App\Services\Access\RolePermissions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Drivers\FakeDriver;

class ServerMonitorApiTest extends MonitorTestCase
{
    private const READS = ['processes', 'status', 'variables', 'jobs'];

    private function url(string $path): string
    {
        return "/api/connections/{$this->profile->id}/monitor/{$path}";
    }

    private function share(User $user, ConnectionAccessLevel $level): void
    {
        ConnectionShare::query()->updateOrInsert(
            ['connection_profile_id' => $this->profile->id, 'user_id' => $user->id],
            ['access' => $level->value, 'granted_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now()],
        );
        $this->connect($user);
    }

    private function revoke(Permission $permission): void
    {
        DB::table('role_permissions')->where(['role' => Role::DatabaseAdministrator->value, 'permission' => $permission->value])->delete();
        Cache::forget(RolePermissions::CACHE_KEY);
        $this->app->forgetInstance(RolePermissions::class);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function backup(array $attributes): DatabaseBackup
    {
        $backup = new DatabaseBackup;
        $backup->forceFill($attributes + [
            'connection_profile_id' => $this->profile->id, 'connection_name' => 'Shop', 'created_by' => $this->user->id,
            'engine' => DatabaseType::MySQL, 'database' => 'shop', 'content' => BackupContent::Both,
            'kind' => BackupKind::Manual, 'status' => BackupStatus::Completed,
        ])->save();

        return $backup->refresh();
    }

    public function test_reads_need_server_monitor(): void
    {
        $this->actingAs($this->user);
        foreach (self::READS as $read) {
            $this->getJson($this->url($read))->assertOk();
        }

        $this->revoke(Permission::MonitorServers);
        foreach (self::READS as $read) {
            $this->getJson($this->url($read))->assertForbidden();
        }
    }

    public function test_actions_need_server_kill_and_server_monitor(): void
    {
        $this->sessions($this->serverSession('812'));
        $this->revoke(Permission::KillSessions);
        $this->actingAs($this->user)->getJson($this->url('processes'))->assertOk()->assertJsonPath('data.canKill', false);
        $this->postJson($this->url('processes/kill'), ['id' => '812', 'identity' => str_repeat('a', 64)])->assertForbidden();
        $this->postJson($this->url('processes/stop'), ['id' => '812', 'fingerprint' => str_repeat('a', 64)])->assertForbidden();

        DB::table('role_permissions')->insert(['role' => Role::DatabaseAdministrator->value, 'permission' => Permission::KillSessions->value]);
        $this->revoke(Permission::MonitorServers);
        $this->postJson($this->url('processes/kill'), ['id' => '812', 'identity' => str_repeat('a', 64)])->assertForbidden();
        $this->assertSame([], FakeDriver::$killed);
    }

    public function test_shares_decide_who_may_monitor(): void
    {
        $other = User::factory()->role(Role::DatabaseAdministrator)->create();
        $this->actingAs($other)->getJson($this->url('processes'))->assertNotFound();
        $this->getJson($this->url('jobs'))->assertNotFound();

        $this->share($other, ConnectionAccessLevel::Read);
        $this->getJson($this->url('processes'))->assertForbidden();

        $this->share($other, ConnectionAccessLevel::Write);
        $this->getJson($this->url('processes'))->assertOk();
    }

    public function test_processes_have_the_documented_shape(): void
    {
        $this->sessions($this->serverSession('812', 'SELECT 1'));
        $data = $this->actingAs($this->user)->getJson($this->url('processes'))->assertOk()->json('data');

        $this->assertSame(['sessions', 'truncated', 'notice', 'stopUnavailable', 'canKill'], array_keys($data));
        $this->assertTrue($data['canKill']);
        ['fingerprint' => $fingerprint, 'identity' => $identity] = $data['sessions'][0];
        $this->assertSame([
            'id' => '812', 'number' => '812', 'user' => 'app', 'host' => '10.0.0.4', 'database' => 'shop', 'program' => 'php',
            'state' => 'executing', 'active' => true, 'seconds' => 5, 'blockedBy' => [], 'query' => 'SELECT 1', 'system' => false,
            'own' => false, 'fingerprint' => $fingerprint, 'identity' => $identity,
        ], $data['sessions'][0]);

        $this->postJson($this->url('processes/stop'), ['id' => '812', 'fingerprint' => $fingerprint])->assertNoContent();
        $this->postJson($this->url('processes/kill'), ['id' => '812', 'identity' => $identity])->assertNoContent();
        $this->assertSame([['812'], ['812']], [FakeDriver::$stopped, FakeDriver::$killed]);
    }

    public function test_status_and_variables_have_the_documented_shape(): void
    {
        FakeDriver::$status = new ServerStatus('8.0', 10, 3, 100, 42.0, 'queries/s', [new ServerValue('Uptime', '10')]);
        FakeDriver::$variables = new VariableList([new ServerValue('port', '3306')], 'Some are hidden.');

        $status = $this->actingAs($this->user)->getJson($this->url('status'))->assertOk()->json('data');
        $this->assertEqualsWithDelta(now()->getTimestampMs(), $status['readAt'], 5000);
        unset($status['readAt']);
        $this->assertEquals(['version' => '8.0', 'uptimeSeconds' => 10, 'connections' => 3, 'maxConnections' => 100, 'counter' => 42, 'counterLabel' => 'queries/s', 'values' => [['name' => 'Uptime', 'value' => '10']], 'notice' => null], $status);

        $this->getJson($this->url('variables'))->assertOk()->assertExactJson(['data' => ['variables' => [['name' => 'port', 'value' => '3306']], 'notice' => 'Some are hidden.']]);
    }

    public function test_no_response_contains_a_secret(): void
    {
        $this->sessions($this->serverSession('812', "ALTER ROLE bob PASSWORD 'hunter2'"));
        FakeDriver::$variables = new VariableList([new ServerValue('primary_conninfo', 'password=hunter2')]);
        FakeDriver::$status = new ServerStatus('8.0', 1, 1, 1, 1.0, 'queries/s', [new ServerValue('replica.password', 'hunter2')]);
        $this->actingAs($this->user);

        foreach (self::READS as $read) {
            $this->assertStringNotContainsString('hunter2', (string) $this->getJson($this->url($read))->assertOk()->getContent());
        }
    }

    public function test_a_rejected_stop_is_409_with_its_message(): void
    {
        $this->sessions($this->serverSession('812'));
        $this->actingAs($this->user)->postJson($this->url('processes/stop'), ['id' => '812', 'fingerprint' => str_repeat('a', 64)])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'query_changed')
            ->assertJsonPath('error.message', 'This session now runs another query. Nothing was stopped.');
    }

    public function test_ids_are_limited(): void
    {
        $this->actingAs($this->user);
        foreach (['', str_repeat('1', 65), "1'; KILL 2", '1 2', "1\n2", ['1']] as $id) {
            $this->postJson($this->url('processes/kill'), ['id' => $id, 'identity' => str_repeat('a', 64)])->assertUnprocessable();
            $this->postJson($this->url('processes/stop'), ['id' => $id, 'fingerprint' => str_repeat('a', 64)])->assertUnprocessable();
        }
        $this->postJson($this->url('processes/stop'), ['id' => '1', 'fingerprint' => 'x'])->assertUnprocessable();
        $this->postJson($this->url('processes/kill'), ['id' => '1'])->assertUnprocessable();
    }

    public function test_jobs_lists_every_users_pending_jobs_of_this_connection_only(): void
    {
        $other = User::factory()->create(['name' => 'Ada']);
        $elsewhere = ConnectionProfile::factory()->for($this->user)->create();
        $here = ['connection_profile_id' => $this->profile->id];

        $export = DataExport::factory()->for($other)->create($here + ['name' => 'orders', 'status' => ExportStatus::Running]);
        $export->forceFill(['rows_written' => 1200, 'started_at' => now(), 'heartbeat_at' => now(), 'file_path' => 'secret/path.csv'])->save();
        DataExport::factory()->for($this->user)->create($here + ['status' => ExportStatus::Completed]);
        DataExport::factory()->for($this->user)->create(['connection_profile_id' => $elsewhere->id]);
        DataImport::factory()->for($this->user)->create($here + ['name' => 'a.csv', 'status' => ImportStatus::Queued]);
        // Waits for its user, not for a worker.
        DataImport::factory()->for($this->user)->create($here + ['name' => 'b.csv', 'status' => ImportStatus::Ready]);

        $source = $this->backup(['connection_profile_id' => $elsewhere->id]);
        $safety = $this->backup(['kind' => BackupKind::Safety, 'status' => BackupStatus::Running, 'bytes' => 12 * 1024 * 1024, 'heartbeat_at' => now(), 'file_path' => 'secret/path.dbsb']);
        $restore = new DatabaseRestore;
        $restore->forceFill(['backup_id' => $source->id, 'safety_backup_id' => $safety->id, 'target_connection_id' => $this->profile->id, 'target_connection_name' => 'Shop', 'target_database' => 'shop', 'mode' => RestoreMode::cases()[0], 'created_by' => $other->id, 'status' => RestoreStatus::Running])->save();

        $response = $this->actingAs($this->user)->getJson($this->url('jobs'))->assertOk();
        /** @var array<string, array<string, string|null>> $jobs */
        $jobs = array_column((array) $response->json('data.jobs'), null, 'id');

        $this->assertEqualsCanonicalizing(['export', 'import', 'backup', 'restore'], array_column($jobs, 'kind'));
        $this->assertSame(['kind', 'id', 'name', 'user', 'status', 'progress', 'startedAt'], array_keys($jobs[$export->id]));
        $this->assertSame(['orders', 'Ada', 'running', '1,200 rows'], [$jobs[$export->id]['name'], $jobs[$export->id]['user'], $jobs[$export->id]['status'], $jobs[$export->id]['progress']]);
        $this->assertSame(['shop (safety backup)', '12 MB'], [$jobs[$safety->id]['name'], $jobs[$safety->id]['progress']]);
        $this->assertNotNull($response->json('data.worker.status'));
        $this->assertStringNotContainsString('path', (string) $response->getContent());
    }
}
