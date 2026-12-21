<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Enums\Backup\BackupContent;
use App\Enums\Backup\BackupKind;
use App\Enums\Backup\BackupStatus;
use App\Enums\Backup\ScheduleFrequency;
use App\Enums\Role;
use App\Jobs\RunBackup;
use App\Models\BackupSchedule;
use App\Models\DatabaseBackup;
use App\Models\User;
use App\Services\Access\ConnectionSharing;
use App\Services\Backup\BackupRetention;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\BackupScheduleService;
use App\Services\Backup\BackupStorage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\PendingCommand;
use Illuminate\Validation\ValidationException;

class BackupScheduleTest extends BackupTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-22 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function command(string $name): void
    {
        $command = $this->artisan($name);
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->assertSuccessful()->run();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function schedule(array $data = []): BackupSchedule
    {
        return $this->app->make(BackupScheduleService::class)->create($this->user, $this->profile, $data + [
            'database' => 'shop',
            'content' => 'both',
            'frequency' => 'daily',
            'time' => '02:00',
            'keep_last' => 3,
        ]);
    }

    private function completedFor(BackupSchedule $schedule, string $createdAt, ?string $expiresAt = null): DatabaseBackup
    {
        Carbon::setTestNow($createdAt);
        $backup = $this->backup(['schedule_id' => $schedule->id, 'kind' => BackupKind::Scheduled, 'status' => BackupStatus::Completed, 'expires_at' => $expiresAt]);
        $storage = $this->app->make(BackupStorage::class);
        file_put_contents($storage->begin($backup, 'sql.gz'), 'x');
        $storage->commit($backup);
        $backup->save();
        Carbon::setTestNow('2026-12-22 10:00:00');

        return $backup;
    }

    public function test_due_schedule_starts_a_backup_as_its_creator(): void
    {
        Queue::fake();
        $schedule = $this->schedule(['tables' => [['schema' => null, 'name' => 'orders']]]);
        $this->assertSame('2026-12-23 02:00:00', $schedule->next_run_at?->format('Y-m-d H:i:s'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup_schedule.created']);

        Carbon::setTestNow('2026-12-23 02:00:30');
        $this->command('backups:run-due');

        Queue::assertPushedOn('backups', RunBackup::class);
        $backup = DatabaseBackup::query()->sole();
        $this->assertSame(BackupKind::Scheduled, $backup->kind);
        $this->assertSame($schedule->id, $backup->schedule_id);
        $this->assertSame($this->user->id, $backup->created_by);
        $this->assertSame([['schema' => null, 'name' => 'orders']], $backup->tables);
        $schedule->refresh();
        $this->assertSame('2026-12-24 02:00:00', $schedule->next_run_at?->format('Y-m-d H:i:s'));
        $this->assertSame('queued', $schedule->last_status);

        // Not due again in the same minute.
        $this->command('backups:run-due');
        $this->assertSame(1, DatabaseBackup::query()->count());
    }

    public function test_missed_runs_run_once(): void
    {
        Queue::fake();
        $schedule = $this->schedule();

        Carbon::setTestNow('2026-12-27 11:00:00');
        $this->command('backups:run-due');
        $this->command('backups:run-due');

        $this->assertSame(1, DatabaseBackup::query()->count());
        $this->assertSame('2026-12-28 02:00:00', $schedule->refresh()->next_run_at?->format('Y-m-d H:i:s'));
    }

    public function test_creator_without_access_records_a_skipped_failure(): void
    {
        Queue::fake();
        $schedule = $this->schedule();
        $this->user->forceFill(['is_active' => false])->save();

        Carbon::setTestNow('2026-12-23 02:01:00');
        $this->command('backups:run-due');

        Queue::assertNothingPushed();
        $backup = DatabaseBackup::query()->sole();
        $this->assertSame(BackupStatus::Failed, $backup->status);
        $this->assertSame('skipped', $backup->error_code);
        $this->assertStringStartsWith('Skipped: ', (string) $backup->error);
        $this->assertSame('skipped', $schedule->refresh()->last_status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.failed']);
    }

    public function test_keep_last_and_keep_days_prune(): void
    {
        $schedule = $this->schedule(['keep_last' => 2]);
        $oldest = $this->completedFor($schedule, '2026-12-18 02:00');
        $middle = $this->completedFor($schedule, '2026-12-19 02:00');
        $newest = $this->completedFor($schedule, '2026-12-20 02:00');
        $expired = $this->backup(['status' => BackupStatus::Completed, 'expires_at' => now()->subMinute()]);
        $manual = $this->backup(['database' => 'crm', 'status' => BackupStatus::Completed]);

        $removed = $this->app->make(BackupRetention::class)->prune($schedule);

        $this->assertSame(1, $removed);
        $this->assertModelMissing($oldest);
        $this->assertModelExists($middle);
        $this->assertModelExists($newest);

        $this->command('backups:prune');
        $this->assertModelMissing($expired);
        $this->assertModelExists($manual);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backups.pruned']);
        $this->assertCount(2, array_filter($this->files(), static fn (string $file): bool => str_ends_with($file, '.sql.gz')));
    }

    public function test_deleting_a_schedule_with_and_without_its_backups(): void
    {
        $service = $this->app->make(BackupScheduleService::class);
        $kept = $this->schedule(['keep_days' => 10, 'keep_last' => null]);
        $keptBackup = $this->completedFor($kept, '2026-12-20 02:00');
        $service->delete($this->user, $kept, false);

        $this->assertModelMissing($kept);
        $keptBackup->refresh();
        $this->assertModelExists($keptBackup);
        $this->assertSame('2027-01-01', $keptBackup->expires_at?->format('Y-m-d'));
        $this->assertNull($keptBackup->schedule_id);

        $gone = $this->schedule(['database' => 'crm']);
        $goneBackup = $this->completedFor($gone, '2026-12-20 02:00');
        $service->delete($this->user, $gone, true);
        $this->assertModelMissing($goneBackup);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup_schedule.deleted']);
    }

    public function test_validation_needs_one_retention_rule(): void
    {
        try {
            $this->schedule(['keep_last' => null, 'keep_days' => null]);
            $this->fail('A schedule without retention was saved.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('keep_last', $exception->errors());
        }

        foreach ([['frequency' => 'weekly'], ['time' => '25:00'], ['keep_last' => 0], ['database' => 'nope'], ['tables' => [['schema' => null, 'name' => 'missing']]]] as $bad) {
            try {
                $this->schedule($bad);
                $this->fail('Accepted '.json_encode($bad));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, BackupSchedule::query()->count());
    }

    public function test_a_transferred_connection_takes_its_schedules_along(): void
    {
        $schedule = $this->schedule();
        $newOwner = User::factory()->role(Role::DatabaseAdministrator)->create();
        $admin = User::factory()->role(Role::SuperAdministrator)->create();

        $this->app->make(ConnectionSharing::class)->transfer($admin, $this->profile, $newOwner);

        $this->assertSame($newOwner->id, $schedule->refresh()->created_by);
    }

    public function test_a_finished_scheduled_backup_updates_the_schedule(): void
    {
        Queue::fake();
        $schedule = $this->schedule();
        Carbon::setTestNow('2026-12-23 02:00:30');
        $this->command('backups:run-due');

        $this->app->make(BackupRunner::class)->run(DatabaseBackup::query()->sole()->id);

        $this->assertSame('completed', $schedule->refresh()->last_status);
        $this->assertSame(BackupContent::Both, DatabaseBackup::query()->sole()->content);
        $this->assertSame(ScheduleFrequency::Daily, $schedule->frequency);
    }
}
