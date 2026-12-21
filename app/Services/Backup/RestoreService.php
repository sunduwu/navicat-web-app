<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Data\Backup\RestoreRequest;
use App\Enums\Backup\BackupContent;
use App\Enums\Backup\BackupStatus;
use App\Enums\Backup\EngineFamily;
use App\Enums\Backup\RestoreMode;
use App\Enums\Backup\RestoreStatus;
use App\Enums\DatabaseType;
use App\Enums\Permission;
use App\Exceptions\Backup\BackupFailedException;
use App\Exceptions\Backup\BackupRejectedException;
use App\Jobs\RunRestore;
use App\Models\DatabaseBackup;
use App\Models\DatabaseRestore;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Database\ConnectionConfigFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Starting and cancelling restores (Phase 9B). Into a new database by default; into the
 * original only on the backup's own connection, with the name typed, and after a safety
 * backup (taken by RestoreRunner).
 */
class RestoreService
{
    private const NETWORK_NAME = '/^[A-Za-z0-9_][A-Za-z0-9_$-]{0,62}$/';

    public function __construct(
        private readonly BackupAccess $access,
        private readonly BackupStorage $storage,
        private readonly BackupStrategyFactory $strategies,
        private readonly ConnectionConfigFactory $configs,
        private readonly AuditLogger $audit,
        private readonly RestoreRunner $runner,
    ) {}

    /**
     * @throws AuthorizationException|ValidationException|BackupRejectedException
     */
    public function start(User $user, DatabaseBackup $backup, RestoreRequest $request): DatabaseRestore
    {
        if (! $this->access->canRestoreFrom($user, $backup)) {
            throw new AuthorizationException;
        }
        $target = $request->target;
        Gate::forUser($user)->authorize(Permission::RestoreDatabases->value, $target);

        if (! $this->storage->verify($backup)) {
            throw ValidationException::withMessages(['backup' => ['This backup file is damaged or missing.']]);
        }

        // A restore whose worker died must not keep the database blocked.
        $this->runner->failStalled();

        $family = EngineFamily::of($backup->engine);
        if ($family !== EngineFamily::of($target->type)) {
            throw ValidationException::withMessages(['connection' => [sprintf('This backup is from %s; restore it into %s connection.', $backup->engine->label(), $family->label())]]);
        }

        $database = $request->database;
        if ($request->mode === RestoreMode::Original) {
            if ($target->id !== $backup->connection_profile_id || $database !== $backup->database) {
                throw ValidationException::withMessages(['mode' => ['A backup goes back into its original database only on its own connection.']]);
            }
            if ($backup->content === BackupContent::Structure) {
                throw ValidationException::withMessages(['mode' => ['A structure-only backup would empty these tables; restore it into a new database.']]);
            }
            if ($request->confirmation !== $database) {
                throw ValidationException::withMessages(['confirmation' => ['Type the database name exactly to confirm.']]);
            }
        } else {
            if ($backup->content === BackupContent::Data) {
                throw ValidationException::withMessages(['mode' => ['A data-only backup goes back into its original database: a new one has no tables to fill.']]);
            }
            $this->assertNewName($target->type, $database);
            $strategy = $this->strategies->for($target->type);
            try {
                $exists = $strategy->databaseExists($this->configs->fromProfile($target), $database);
            } catch (BackupFailedException $exception) {
                throw ValidationException::withMessages(['database' => [$exception->getMessage()]]);
            }
            if ($exists) {
                throw ValidationException::withMessages(['database' => [sprintf('Database %s already exists.', $database)]]);
            }
        }

        if (DatabaseRestore::query()->where('target_connection_id', $target->id)->where('target_database', $database)
            ->whereIn('status', [RestoreStatus::Queued->value, RestoreStatus::Running->value])->exists()) {
            throw new BackupRejectedException('already_running', sprintf('A restore into %s is already running.', $database), 409);
        }

        $warning = EngineFamily::crossFlavourWarning($backup->engine, $target->type);
        $restore = new DatabaseRestore;
        $restore->forceFill([
            'backup_id' => $backup->id,
            'target_connection_id' => $target->id,
            'target_connection_name' => $target->name,
            'target_database' => $database,
            'mode' => $request->mode,
            'keep_owners' => $request->keepOwners,
            'status' => RestoreStatus::Queued,
            'warnings' => $warning === null ? null : [$warning],
            'created_by' => $user->id,
        ])->save();

        RunRestore::dispatch($restore->id);
        $this->audit->record('restore.started', $user, self::context($restore));

        return $restore;
    }

    /**
     * @throws AuthorizationException|BackupRejectedException
     */
    public function cancel(User $user, DatabaseRestore $restore): DatabaseRestore
    {
        if ($restore->created_by !== $user->id) {
            throw new AuthorizationException;
        }

        $cancelled = DatabaseRestore::query()->whereKey($restore->id)->where('status', RestoreStatus::Queued->value)
            ->update(['status' => RestoreStatus::Cancelled->value, 'finished_at' => now(), 'error_code' => 'cancelled', 'error' => 'Cancelled. The database was not changed.']) > 0;
        if (! $cancelled && DatabaseRestore::query()->whereKey($restore->id)->where('status', RestoreStatus::Running->value)->update(['cancel_requested_at' => now()]) === 0) {
            throw new BackupRejectedException('already_finished', 'This restore has already ended.', 409);
        }

        // The safety backup it waits for stops too.
        if (! $cancelled && $restore->refresh()->safety_backup_id !== null) {
            DatabaseBackup::query()->whereKey($restore->safety_backup_id)->where('status', BackupStatus::Running->value)->update(['cancel_requested_at' => now()]);
        }

        $this->audit->record('restore.cancelled', $user, self::context($restore));

        return $restore->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    public static function context(DatabaseRestore $restore): array
    {
        return [
            'restore_id' => $restore->id,
            'backup_id' => $restore->backup_id,
            'target_connection_id' => $restore->target_connection_id,
            'database' => $restore->target_database,
            'mode' => $restore->mode->value,
            'keep_owners' => $restore->keep_owners,
        ];
    }

    /**
     * @throws ValidationException
     */
    private function assertNewName(DatabaseType $type, string $name): void
    {
        // SQLite file names are checked by its strategy (databaseExists()).
        if ($type !== DatabaseType::SQLite && preg_match(self::NETWORK_NAME, $name) !== 1) {
            throw ValidationException::withMessages(['database' => ['A database name may only hold letters, digits, “_”, “$” and “-”.']]);
        }
    }
}
