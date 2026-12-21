<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Data\Backup\BackupRequest;
use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupContent;
use App\Enums\Backup\BackupStatus;
use App\Enums\ConnectionAccessLevel;
use App\Enums\Role;
use App\Exceptions\Backup\BackupRejectedException;
use App\Jobs\RunBackup;
use App\Models\AuditLog;
use App\Models\ConnectionShare;
use App\Models\DatabaseBackup;
use App\Models\User;
use App\Services\Backup\BackupLocks;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\BackupService;
use App\Services\Backup\BackupStorage;
use App\Services\Backup\Process\ToolWorkspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

class BackupRunTest extends BackupTestCase
{
    /**
     * @param  list<string>  $tables
     */
    private function start(?User $user = null, array $tables = [], string $database = 'shop', BackupContent $content = BackupContent::Both): DatabaseBackup
    {
        return $this->app->make(BackupService::class)->start($user ?? $this->user, $this->profile, new BackupRequest($database, array_map(static fn (string $name): TableReference => new TableReference($name), $tables), $content));
    }

    private function runBackup(DatabaseBackup $backup): DatabaseBackup
    {
        $this->app->make(BackupRunner::class)->run($backup->id);

        return $backup->refresh();
    }

    public function test_owner_backup_completes_with_size_checksum_and_audit(): void
    {
        Queue::fake();
        $backup = $this->start(tables: ['orders']);

        Queue::assertPushedOn('backups', RunBackup::class);
        $this->assertSame(BackupStatus::Queued, $backup->status);
        $this->assertSame([['schema' => null, 'name' => 'orders']], $backup->tables);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.queued', 'user_id' => $this->user->id]);

        $backup = $this->runBackup($backup);

        $this->assertSame(BackupStatus::Completed, $backup->status, (string) $backup->error);
        $this->assertSame(3000, $backup->bytes);
        $this->assertSame(hash('sha256', str_repeat('x', 3000)), $backup->checksum);
        $this->assertSame([$backup->id.'.sql.gz'], $this->files());
        $this->assertSame('fake-1.0', $backup->server_version);
        $this->assertSame('built-in', $backup->tool);
        $this->assertNull($backup->expires_at);
        $this->assertNotNull($backup->finished_at);
        $completed = AuditLog::query()->where('action', 'backup.completed')->sole();
        $this->assertSame(3000, $completed->context['bytes']);
        $this->assertSame(['orders'], array_map(static fn ($table): string => $table->name, $this->strategy->backups[0]->tables));
    }

    public function test_shares_and_users_without_permission_cannot_start(): void
    {
        Queue::fake();
        $owner = $this->user;
        foreach ([ConnectionAccessLevel::Write, ConnectionAccessLevel::Read] as $level) {
            $shared = User::factory()->role(Role::DatabaseAdministrator)->create();
            (new ConnectionShare)->forceFill(['connection_profile_id' => $this->profile->id, 'user_id' => $shared->id, 'access' => $level, 'granted_by' => $owner->id])->save();
            try {
                $this->start($shared);
                $this->fail($level->value.' share started a backup.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        $readOnly = User::factory()->role(Role::ReadOnly)->create();
        $this->profile->forceFill(['user_id' => $readOnly->id])->save();
        $this->expectException(AuthorizationException::class);
        $this->start($readOnly);
    }

    public function test_unknown_table_is_refused_before_queueing(): void
    {
        Queue::fake();

        try {
            $this->start(tables: ['orders', 'missing']);
            $this->fail('An unknown table was queued.');
        } catch (ValidationException $exception) {
            $this->assertSame(['tables' => ['Table missing does not exist in shop.']], $exception->errors());
        }

        try {
            $this->start(database: 'nope');
            $this->fail('An unknown database was queued.');
        } catch (ValidationException $exception) {
            $this->assertSame(['database' => ['Database nope does not exist on this connection.']], $exception->errors());
        }

        $this->assertSame(0, DatabaseBackup::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_one_backup_per_database_at_a_time(): void
    {
        Queue::fake();
        $this->backup(['status' => BackupStatus::Running, 'heartbeat_at' => now()]);

        try {
            $this->start();
            $this->fail('A second backup of shop was queued.');
        } catch (BackupRejectedException $exception) {
            $this->assertSame('A backup of shop is already running.', $exception->getMessage());
            $this->assertSame(409, $exception->status);
        }

        // Another database of the same connection may be backed up meanwhile.
        $this->assertSame('crm', $this->start(database: 'crm')->database);
    }

    public function test_too_many_pending_backups_are_refused(): void
    {
        Queue::fake();
        $this->limits(maxPending: 1);
        $this->start(database: 'crm');

        $this->expectExceptionMessage('You already have 1 backups waiting or running.');
        $this->start();
    }

    public function test_cancel_stops_a_running_backup_and_removes_the_file(): void
    {
        Queue::fake();
        $backup = $this->start();
        $this->strategy->beforeChunk = function (int $chunk) use ($backup): void {
            if ($chunk === 2) {
                $this->app->make(BackupService::class)->cancel($this->user, $backup->refresh());
            }
        };

        $backup = $this->runBackup($backup);

        $this->assertSame(BackupStatus::Cancelled, $backup->status);
        $this->assertSame([], $this->files());
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.cancelled']);

        // A queued backup is cancelled at once and never runs.
        $queued = $this->start();
        $this->app->make(BackupService::class)->cancel($this->user, $queued);
        $this->assertSame(BackupStatus::Cancelled, $this->runBackup($queued)->status);
        $this->assertCount(1, $this->strategy->backups);
    }

    public function test_a_backup_that_runs_out_of_room_stops_and_leaves_no_file(): void
    {
        Queue::fake();
        $backup = $this->start();
        $this->strategy->beforeChunk = function (int $chunk): void {
            if ($chunk === 3) {
                $this->free = 99;
            }
        };

        $backup = $this->runBackup($backup);

        $this->assertSame(BackupStatus::Failed, $backup->status);
        $this->assertSame('disk_full', $backup->error_code);
        $this->assertSame('The server does not have enough free disk space for this backup.', $backup->error);
        $this->assertSame([], $this->files());
        $this->assertNull($backup->checksum);
    }

    public function test_a_backup_over_the_total_limit_stops_too(): void
    {
        Queue::fake();
        $this->limits(maxTotalBytes: 2500);

        $backup = $this->runBackup($this->start());

        $this->assertSame('disk_full', $backup->error_code);
        $this->assertSame([], $this->files());
    }

    public function test_a_stalled_backup_is_failed_and_cleaned(): void
    {
        $stalled = $this->backup(['status' => BackupStatus::Running, 'started_at' => now()->subHour(), 'heartbeat_at' => now()->subMinutes(20), 'file_path' => 'stalled.sql.gz']);
        mkdir($this->root, 0777, true);
        file_put_contents($this->root.DIRECTORY_SEPARATOR.'stalled.sql.gz.part', 'half');
        $alive = $this->backup(['database' => 'crm', 'status' => BackupStatus::Running, 'heartbeat_at' => now()->subSeconds(30)]);

        $this->assertSame(1, $this->app->make(BackupRunner::class)->failStalled());

        $stalled->refresh();
        $this->assertSame(BackupStatus::Failed, $stalled->status);
        $this->assertSame('worker_stopped', $stalled->error_code);
        $this->assertSame('The worker stopped while this backup was running.', $stalled->error);
        $this->assertSame([], $this->files());
        $this->assertSame(BackupStatus::Running, $alive->refresh()->status);

        // The queue giving up on the job does the same at once.
        $lost = $this->backup(['database' => 'crm', 'status' => BackupStatus::Running, 'heartbeat_at' => now()]);
        (new RunBackup($lost->id))->failed(null);
        $this->assertSame('worker_stopped', $lost->refresh()->error_code);
    }

    public function test_runner_rechecks_permission_as_the_creator(): void
    {
        Queue::fake();
        $backup = $this->start();
        $this->user->forceFill(['is_active' => false])->save();

        $backup = $this->runBackup($backup);

        $this->assertSame(BackupStatus::Failed, $backup->status);
        $this->assertSame('You no longer may back up this connection.', $backup->error);
        $this->assertSame([], $this->strategy->backups);
    }

    public function test_a_strategy_failure_is_saved_with_its_message(): void
    {
        Queue::fake();
        $this->strategy->failBackup = 'mysqldump failed: Access denied';

        $backup = $this->runBackup($this->start());

        $this->assertSame(BackupStatus::Failed, $backup->status);
        $this->assertSame('backup_failed', $backup->error_code);
        $this->assertSame('mysqldump failed: Access denied', $backup->error);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.failed']);
    }

    public function test_a_backup_whose_worker_died_does_not_block_the_next_one(): void
    {
        Queue::fake();
        $stale = $this->start();
        DatabaseBackup::query()->whereKey($stale->id)->update(['status' => BackupStatus::Running->value, 'heartbeat_at' => now()->subHour()]);
        $this->assertTrue($this->app->make(BackupLocks::class)->lock('run:'.$this->profile->id.':'.sha1('shop'), 3600)->get());

        $again = $this->start();

        $this->assertSame(BackupStatus::Failed, $stale->refresh()->status);
        $this->assertSame(BackupStatus::Completed, $this->runBackup($again)->status, (string) $again->refresh()->error);
    }

    public function test_ending_a_finished_backup_never_deletes_its_file(): void
    {
        $backup = $this->runBackup($this->start());
        $this->assertSame(BackupStatus::Completed, $backup->status);

        $this->assertFalse($this->app->make(BackupRunner::class)->abandon($backup));

        $this->assertTrue($this->app->make(BackupStorage::class)->exists($backup->refresh()));
        $this->assertSame(BackupStatus::Completed, $backup->status);
    }

    public function test_prune_removes_orphaned_partial_files_and_old_work_folders(): void
    {
        $running = $this->start();
        DatabaseBackup::query()->whereKey($running->id)->update(['status' => BackupStatus::Running->value, 'heartbeat_at' => now(), 'file_path' => $running->id.'.sql.gz']);
        $storage = $this->app->make(BackupStorage::class);
        @mkdir($storage->root(), 0700, true);
        $live = $storage->root().DIRECTORY_SEPARATOR.$running->id.'.sql.gz.part';
        $orphans = [$storage->root().DIRECTORY_SEPARATOR.'01aaaaaa-0000-7000-8000-000000000000.sql.gz.part', $storage->root().DIRECTORY_SEPARATOR.'01aaaaaa-0000-7000-8000-000000000001.sqlite.gz.part.sqlite'];
        foreach ([$live, ...$orphans] as $file) {
            file_put_contents($file, 'x');
            touch($file, time() - 7200);
        }

        $work = storage_path('framework/testing/dbstudio_it_work_prune');
        $old = ToolWorkspace::create($work);
        $oldFile = $old->file('pgpass', 'secret');
        touch(dirname($oldFile), time() - 3 * 86400);
        $fresh = ToolWorkspace::create($work);
        $freshFile = $fresh->file('my.cnf', 'secret');

        $removed = ToolWorkspace::prune($work, 86400);
        $storage->pruneOrphans();

        $this->assertSame(1, $removed);
        $this->assertDirectoryDoesNotExist(dirname($oldFile));
        $this->assertFileExists($freshFile);
        $this->assertFileExists($live);
        foreach ($orphans as $orphan) {
            $this->assertFileDoesNotExist($orphan);
        }
        $fresh->destroy();
        (new Filesystem)->deleteDirectory($work);
    }

    public function test_discard_removes_the_uncompressed_sqlite_copy_too(): void
    {
        $backup = $this->backup(['file_path' => null]);
        $storage = $this->app->make(BackupStorage::class);
        $part = $storage->begin($backup, 'sqlite.gz');
        file_put_contents($part.'.sqlite', 'copy');

        $storage->discard($backup);

        $this->assertFileDoesNotExist($part.'.sqlite');
    }
}
