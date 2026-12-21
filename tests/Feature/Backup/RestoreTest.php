<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Data\Backup\BackupRequest;
use App\Data\Backup\RestoreRequest;
use App\Data\Database\Metadata\TableInfo;
use App\Enums\Backup\BackupContent;
use App\Enums\Backup\BackupKind;
use App\Enums\Backup\BackupStatus;
use App\Enums\Backup\RestoreMode;
use App\Enums\Backup\RestoreStatus;
use App\Enums\DatabaseType;
use App\Enums\Role;
use App\Jobs\RunRestore;
use App\Models\ConnectionProfile;
use App\Models\DatabaseBackup;
use App\Models\DatabaseRestore;
use App\Models\User;
use App\Services\Backup\BackupAccess;
use App\Services\Backup\BackupLocks;
use App\Services\Backup\BackupRetention;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\BackupService;
use App\Services\Backup\BackupStorage;
use App\Services\Backup\RestoreRunner;
use App\Services\Backup\RestoreService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Fixtures\Drivers\FakeDriver;

class RestoreTest extends BackupTestCase
{
    /**
     * A completed backup with a real file and checksum.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function completed(array $attributes = []): DatabaseBackup
    {
        $backup = $this->backup($attributes + ['status' => BackupStatus::Completed]);
        $storage = $this->app->make(BackupStorage::class);
        file_put_contents($storage->begin($backup, 'sql.gz'), 'dump');
        $storage->commit($backup);
        $backup->save();

        return $backup->refresh();
    }

    private function restore(DatabaseBackup $backup, RestoreMode $mode = RestoreMode::NewDatabase, string $database = 'shop_restored', ?string $confirmation = null, bool $keepOwners = true, ?ConnectionProfile $target = null, ?User $user = null): DatabaseRestore
    {
        return $this->app->make(RestoreService::class)->start($user ?? $this->user, $backup, new RestoreRequest($target ?? $this->profile, $mode, $database, $confirmation, $keepOwners));
    }

    private function runRestore(DatabaseRestore $restore): DatabaseRestore
    {
        $this->app->make(RestoreRunner::class)->run($restore->id);

        return $restore->refresh();
    }

    /**
     * @param  array<string, string>  $expected
     */
    private function assertRefused(array $expected, \Closure $start): void
    {
        try {
            $start();
            $this->fail('The restore was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame(array_map(static fn (string $message): array => [$message], $expected), $exception->errors());
        }
        $this->assertSame(0, DatabaseRestore::query()->count());
    }

    public function test_new_database_restore_creates_then_restores(): void
    {
        Queue::fake();
        $restore = $this->restore($this->completed(), keepOwners: false);
        Queue::assertPushedOn('backups', RunRestore::class);
        $this->assertDatabaseHas('audit_logs', ['action' => 'restore.started']);

        $restore = $this->runRestore($restore);

        $this->assertSame(RestoreStatus::Completed, $restore->status, (string) $restore->error);
        $this->assertSame(['createDatabase:shop_restored', 'restore:shop_restored'], $this->strategy->calls);
        $this->assertFalse($this->strategy->restores[0]->keepOwners);
        $this->assertFalse($this->strategy->restores[0]->original);
        $this->assertNull($restore->safety_backup_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'restore.completed']);
    }

    public function test_original_restore_needs_the_exact_name(): void
    {
        Queue::fake();
        $backup = $this->completed();
        $this->assertRefused(['confirmation' => 'Type the database name exactly to confirm.'], fn () => $this->restore($backup, RestoreMode::Original, 'shop', 'Shop'));
        $this->assertRefused(['confirmation' => 'Type the database name exactly to confirm.'], fn () => $this->restore($backup, RestoreMode::Original, 'shop', null));

        $this->assertSame(RestoreMode::Original, $this->restore($backup, RestoreMode::Original, 'shop', 'shop')->mode);
    }

    public function test_original_restore_only_into_its_own_connection(): void
    {
        Queue::fake();
        $backup = $this->completed();
        $other = ConnectionProfile::factory()->for($this->user)->create();

        $this->assertRefused(['mode' => 'A backup goes back into its original database only on its own connection.'], fn () => $this->restore($backup, RestoreMode::Original, 'shop', 'shop', target: $other));
        $this->assertRefused(['mode' => 'A backup goes back into its original database only on its own connection.'], fn () => $this->restore($backup, RestoreMode::Original, 'crm', 'crm'));
    }

    public function test_original_restore_never_starts_without_a_completed_safety_backup(): void
    {
        Queue::fake();
        $backup = $this->completed();
        $this->strategy->failBackup = 'mysqldump failed: Access denied';

        $restore = $this->runRestore($this->restore($backup, RestoreMode::Original, 'shop', 'shop'));

        $this->assertSame(RestoreStatus::Failed, $restore->status);
        $this->assertSame('safety_backup_failed', $restore->error_code);
        $this->assertSame('The safety backup failed: mysqldump failed: Access denied. The database was not changed.', $restore->error);
        $this->assertSame(['backup:shop'], $this->strategy->calls);
        $safety = DatabaseBackup::query()->findOrFail($restore->safety_backup_id);
        $this->assertSame(BackupKind::Safety, $safety->kind);
        $this->assertSame(BackupContent::Both, $safety->content);
        $this->assertSame(BackupStatus::Failed, $safety->status);

        // Cancelled during the safety backup: nothing is changed either.
        $this->strategy->failBackup = null;
        $this->strategy->calls = [];
        $second = $this->restore($backup, RestoreMode::Original, 'shop', 'shop');
        $this->strategy->beforeChunk = function (int $chunk) use ($second): void {
            if ($chunk === 2) {
                $this->app->make(RestoreService::class)->cancel($this->user, $second->refresh());
            }
        };
        $second = $this->runRestore($second);
        $this->assertSame(RestoreStatus::Cancelled, $second->status);
        $this->assertSame('Cancelled. The database was not changed.', $second->error);
        $this->assertSame(['backup:shop'], $this->strategy->calls);
    }

    public function test_structure_only_never_goes_into_the_original(): void
    {
        Queue::fake();
        $backup = $this->completed(['content' => BackupContent::Structure]);

        $this->assertRefused(['mode' => 'A structure-only backup would empty these tables; restore it into a new database.'], fn () => $this->restore($backup, RestoreMode::Original, 'shop', 'shop'));
    }

    public function test_data_only_original_empties_covered_tables_after_the_safety_backup(): void
    {
        Queue::fake();
        $backup = $this->completed(['content' => BackupContent::Data, 'tables' => [['schema' => null, 'name' => 'orders']]]);

        $restore = $this->runRestore($this->restore($backup, RestoreMode::Original, 'shop', 'shop'));

        $this->assertSame(RestoreStatus::Completed, $restore->status, (string) $restore->error);
        $this->assertSame(['backup:shop', 'emptyTables:shop:orders', 'restore:shop'], $this->strategy->calls);
        $this->assertSame(['orders'], array_map(static fn ($table): string => $table->name, $this->strategy->backups[0]->tables), 'The safety backup covers the touched tables.');
        $this->assertSame(BackupContent::Both, $this->strategy->backups[0]->content);
        $this->assertTrue($this->strategy->restores[0]->original);
        $safety = DatabaseBackup::query()->findOrFail($restore->safety_backup_id);
        $this->assertSame(BackupStatus::Completed, $safety->status);
        $this->assertNotNull($safety->expires_at);
    }

    public function test_other_family_is_refused_and_mariadb_to_mysql_warns(): void
    {
        Queue::fake();
        $pg = ConnectionProfile::factory()->for($this->user)->create(['type' => DatabaseType::PostgreSQL]);
        $this->assertRefused(['connection' => 'This backup is from MySQL; restore it into a MySQL or MariaDB connection.'], fn () => $this->restore($this->completed(), target: $pg));

        $restore = $this->restore($this->completed(['engine' => DatabaseType::MariaDB]));
        $this->assertSame(['This backup comes from MariaDB; MariaDB dumps often fail to load into MySQL.'], $restore->warnings);
    }

    public function test_existing_new_database_name_is_refused(): void
    {
        Queue::fake();
        $this->strategy->databases['shop_copy'] = true;

        $this->assertRefused(['database' => 'Database shop_copy already exists.'], fn () => $this->restore($this->completed(), database: 'shop_copy'));
        $this->assertRefused(['database' => 'A database name may only hold letters, digits, “_”, “$” and “-”.'], fn () => $this->restore($this->completed(), database: 'x;drop'));
    }

    public function test_one_restore_per_target_database_at_a_time(): void
    {
        Queue::fake();
        $backup = $this->completed();
        $this->restore($backup, database: 'copy_one');

        $this->expectExceptionMessage('A restore into copy_one is already running.');
        $this->restore($backup, database: 'copy_one');
    }

    public function test_warnings_give_completed_with_warnings(): void
    {
        Queue::fake();
        $this->strategy->warnings = ['pg_restore: error: role "app" does not exist'];

        $restore = $this->runRestore($this->restore($this->completed()));

        $this->assertSame(RestoreStatus::CompletedWithWarnings, $restore->status);
        $this->assertSame(['pg_restore: error: role "app" does not exist'], $restore->warnings);
    }

    public function test_damaged_file_is_refused(): void
    {
        Queue::fake();
        $backup = $this->completed();
        file_put_contents($this->app->make(BackupStorage::class)->path($backup), 'changed');

        $this->assertRefused(['backup' => 'This backup file is damaged or missing.'], fn () => $this->restore($backup));
    }

    public function test_restore_needs_permission_on_the_target(): void
    {
        Queue::fake();
        $backup = $this->completed();
        $developer = User::factory()->role(Role::Developer)->create();
        $theirs = ConnectionProfile::factory()->for($developer)->create();

        $this->expectException(AuthorizationException::class);
        $this->restore($backup, target: $theirs);
    }

    public function test_a_failed_original_restore_points_to_its_safety_backup(): void
    {
        Queue::fake();
        $this->strategy->failRestore = 'mysql failed: syntax error';

        $restore = $this->runRestore($this->restore($this->completed(), RestoreMode::Original, 'shop', 'shop'));

        $this->assertSame(RestoreStatus::Failed, $restore->status);
        $this->assertStringStartsWith('mysql failed: syntax error Restore from the safety backup of ', (string) $restore->error);
        $this->assertStringEndsWith(' to go back.', (string) $restore->error);
    }

    public function test_the_backup_of_a_pending_restore_is_neither_deleted_nor_pruned(): void
    {
        Queue::fake();
        $backup = $this->completed(['expires_at' => now()->subDay()]);
        $this->restore($backup);

        $this->assertFalse($this->app->make(BackupAccess::class)->canDelete($this->user, $backup));
        $this->app->make(BackupRetention::class)->pruneAll();

        $this->assertModelExists($backup);
        $this->assertTrue($this->app->make(BackupStorage::class)->exists($backup));
        $this->assertSame(1, DatabaseRestore::query()->count());
    }

    public function test_a_whole_data_only_backup_empties_exactly_the_tables_it_holds(): void
    {
        Queue::fake();
        $backup = $this->app->make(BackupService::class)->start($this->user, $this->profile, new BackupRequest('shop', [], BackupContent::Data));
        $this->app->make(BackupRunner::class)->run($backup->id);
        $backup->refresh();
        $this->assertSame(BackupStatus::Completed, $backup->status, (string) $backup->error);
        $this->assertSame([['schema' => null, 'name' => 'orders'], ['schema' => null, 'name' => 'customers']], $backup->covered_tables);

        // A table made after the backup is left alone.
        FakeDriver::$tables = [new TableInfo('orders'), new TableInfo('customers'), new TableInfo('made_later')];
        $this->strategy->calls = [];
        $restore = $this->runRestore($this->restore($backup, RestoreMode::Original, 'shop', 'shop'));

        $this->assertSame(RestoreStatus::Completed, $restore->status, (string) $restore->error);
        $this->assertContains('emptyTables:shop:orders,customers', $this->strategy->calls);
    }

    public function test_a_data_only_backup_never_goes_into_a_new_database(): void
    {
        Queue::fake();
        $backup = $this->completed(['content' => BackupContent::Data, 'tables' => [['schema' => null, 'name' => 'orders']]]);

        $this->assertRefused(['mode' => 'A data-only backup goes back into its original database: a new one has no tables to fill.'], fn () => $this->restore($backup));
    }

    public function test_a_restore_whose_worker_died_does_not_block_the_next_one(): void
    {
        Queue::fake();
        $backup = $this->completed();
        $stale = $this->restore($backup, database: 'shop_old');
        DatabaseRestore::query()->whereKey($stale->id)->update(['status' => RestoreStatus::Running->value, 'heartbeat_at' => now()->subHour()]);
        // The dead worker still holds its lock.
        $this->assertTrue($this->app->make(BackupLocks::class)->lock('restore:'.$this->profile->id.':'.sha1('shop_old'), 3600)->get());

        $again = $this->restore($backup, database: 'shop_old');

        $this->assertSame(RestoreStatus::Failed, $stale->refresh()->status);
        $this->assertSame(RestoreStatus::Completed, $this->runRestore($again)->status, (string) $again->refresh()->error);
    }
}
