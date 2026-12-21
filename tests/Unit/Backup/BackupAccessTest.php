<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Enums\Backup\BackupKind;
use App\Enums\Backup\BackupStatus;
use App\Enums\Backup\RestoreMode;
use App\Enums\Backup\RestoreStatus;
use App\Enums\Role;
use App\Models\DatabaseRestore;
use App\Models\User;
use App\Services\Backup\BackupAccess;
use Tests\Feature\Backup\BackupTestCase;

class BackupAccessTest extends BackupTestCase
{
    public function test_a_live_connection_needs_backup_permission_on_it(): void
    {
        $access = $this->app->make(BackupAccess::class);
        $backup = $this->backup(['status' => BackupStatus::Completed]);
        $other = User::factory()->role(Role::DatabaseAdministrator)->create();

        $this->assertTrue($access->canSee($this->user, $backup));
        $this->assertTrue($access->canDownload($this->user, $backup));
        $this->assertTrue($access->canRestoreFrom($this->user, $backup));
        $this->assertFalse($access->canSee($other, $backup));
        $this->assertFalse($access->canDelete($other, $backup));

        $queued = $this->backup(['status' => BackupStatus::Queued]);
        $this->assertFalse($access->canDownload($this->user, $queued));
        $this->assertFalse($access->canRestoreFrom($this->user, $queued));
    }

    public function test_a_deleted_connections_backups_stay_with_their_creator_while_allowed(): void
    {
        $access = $this->app->make(BackupAccess::class);
        $backup = $this->backup(['status' => BackupStatus::Completed]);
        $this->profile->delete();
        $backup->refresh();
        $this->assertNull($backup->connection_profile_id);

        $this->assertTrue($access->canSee($this->user, $backup));
        $this->assertTrue($access->canDelete($this->user, $backup));
        $this->assertFalse($access->canSee(User::factory()->role(Role::SuperAdministrator)->create(), $backup));

        $this->user->forceFill(['role' => Role::Developer])->save();
        $this->assertFalse($access->canSee($this->user->refresh(), $backup), 'The role lost database.backup.');

        $this->user->forceFill(['role' => Role::DatabaseAdministrator, 'is_active' => false])->save();
        $this->assertFalse($access->canSee($this->user->refresh(), $backup), 'An inactive creator.');
    }

    public function test_a_safety_backup_cannot_be_deleted_while_its_restore_runs(): void
    {
        $access = $this->app->make(BackupAccess::class);
        $source = $this->backup(['status' => BackupStatus::Completed]);
        $safety = $this->backup(['status' => BackupStatus::Completed, 'kind' => BackupKind::Safety]);
        $restore = new DatabaseRestore;
        $restore->forceFill([
            'backup_id' => $source->id, 'target_connection_id' => $this->profile->id, 'target_connection_name' => 'x',
            'target_database' => 'shop', 'mode' => RestoreMode::Original, 'safety_backup_id' => $safety->id,
            'status' => RestoreStatus::Running, 'created_by' => $this->user->id,
        ])->save();

        $this->assertFalse($access->canDelete($this->user, $safety));

        $restore->forceFill(['status' => RestoreStatus::Failed])->save();
        $this->assertTrue($access->canDelete($this->user, $safety));
    }
}
