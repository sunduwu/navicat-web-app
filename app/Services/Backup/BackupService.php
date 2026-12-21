<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Data\Backup\BackupLimits;
use App\Data\Backup\BackupRequest;
use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupKind;
use App\Enums\Backup\BackupStatus;
use App\Enums\Permission;
use App\Exceptions\Backup\BackupFailedException;
use App\Exceptions\Backup\BackupRejectedException;
use App\Exceptions\Database\DatabaseDriverException;
use App\Jobs\RunBackup;
use App\Models\BackupSchedule;
use App\Models\ConnectionProfile;
use App\Models\DatabaseBackup;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Database\ConnectionConfigFactory;
use App\Services\Database\DatabaseConnectionManager;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Starting, cancelling and deleting backups (Phase 9B). The work itself is done by
 * BackupRunner in the background worker.
 */
class BackupService
{
    public function __construct(
        private readonly BackupStrategyFactory $strategies,
        private readonly BackupTools $tools,
        private readonly DatabaseConnectionManager $connections,
        private readonly ConnectionConfigFactory $configs,
        private readonly BackupLimits $limits,
        private readonly BackupStorage $storage,
        private readonly BackupAccess $access,
        private readonly AuditLogger $audit,
        private readonly BackupRunner $runner,
    ) {}

    /**
     * Checks the request and queues the backup (or, with $queue false, only records it:
     * the caller runs it).
     *
     * @throws AuthorizationException|ValidationException|BackupRejectedException|DatabaseDriverException
     */
    public function start(User $user, ConnectionProfile $profile, BackupRequest $request, BackupKind $kind = BackupKind::Manual, ?BackupSchedule $schedule = null, bool $queue = true): DatabaseBackup
    {
        Gate::forUser($user)->authorize(Permission::BackupDatabases->value, $profile);

        try {
            $this->strategies->for($profile->type);
        } catch (BackupFailedException $exception) {
            throw new BackupRejectedException($exception->errorCode(), $exception->getMessage());
        }

        $availability = $this->tools->availability($profile->type);
        if (! $availability->available) {
            throw new BackupRejectedException('tool_unavailable', (string) $availability->reason);
        }

        $this->assertNames($profile, $request);

        // A backup whose worker died must not keep the database blocked.
        $this->runner->failStalled();

        if (DatabaseBackup::query()->where('connection_profile_id', $profile->id)->where('database', $request->database)
            ->whereIn('status', [BackupStatus::Queued->value, BackupStatus::Running->value])->exists()) {
            throw new BackupRejectedException('already_running', sprintf('A backup of %s is already running.', $request->database), 409);
        }

        if ($kind !== BackupKind::Safety && DatabaseBackup::query()->where('created_by', $user->id)->where('kind', '!=', BackupKind::Safety->value)
            ->whereIn('status', [BackupStatus::Queued->value, BackupStatus::Running->value])->count() >= $this->limits->maxPending) {
            throw new BackupRejectedException('too_many_backups', sprintf('You already have %d backups waiting or running. Wait for one to finish, or cancel one.', $this->limits->maxPending), 429);
        }

        $backup = new DatabaseBackup;
        $backup->forceFill([
            'connection_profile_id' => $profile->id,
            'connection_name' => $profile->name,
            'created_by' => $user->id,
            'schedule_id' => $schedule?->id,
            'engine' => $profile->type,
            'database' => $request->database,
            'tables' => $request->tables === [] ? null : array_map(static fn (TableReference $table): array => ['schema' => $table->schema, 'name' => $table->name], $request->tables),
            'content' => $request->content,
            'kind' => $kind,
            'status' => BackupStatus::Queued,
        ])->save();

        if ($queue) {
            RunBackup::dispatch($backup->id);
        }

        $this->audit->record('backup.queued', $user, self::context($backup));

        return $backup;
    }

    /**
     * @throws AuthorizationException|BackupRejectedException
     */
    public function cancel(User $user, DatabaseBackup $backup): DatabaseBackup
    {
        if (! $this->access->canDelete($user, $backup) && ! $this->access->canSee($user, $backup)) {
            throw new AuthorizationException;
        }

        $cancelled = DatabaseBackup::query()->whereKey($backup->id)->where('status', BackupStatus::Queued->value)
            ->update(['status' => BackupStatus::Cancelled->value, 'finished_at' => now(), 'error_code' => 'cancelled', 'error' => 'Cancelled.']) > 0;
        if (! $cancelled && DatabaseBackup::query()->whereKey($backup->id)->where('status', BackupStatus::Running->value)->update(['cancel_requested_at' => now()]) === 0) {
            throw new BackupRejectedException('already_finished', 'This backup has already ended.', 409);
        }

        $this->audit->record('backup.cancelled', $user, self::context($backup));

        return $backup->refresh();
    }

    /**
     * @throws AuthorizationException|BackupRejectedException
     */
    public function delete(User $user, DatabaseBackup $backup): void
    {
        if (! $this->access->canDelete($user, $backup)) {
            throw new AuthorizationException;
        }
        if ($backup->status->isPending()) {
            throw new BackupRejectedException('still_running', 'Cancel the backup before deleting it.', 409);
        }

        $this->storage->discard($backup);
        $backup->delete();
        $this->audit->record('backup.deleted', $user, self::context($backup));
    }

    /**
     * @return array<string, mixed>
     */
    public static function context(DatabaseBackup $backup): array
    {
        return [
            'backup_id' => $backup->id,
            'connection_id' => $backup->connection_profile_id,
            'database' => $backup->database,
            'scope' => $backup->isWholeDatabase() ? 'database' : 'tables',
            'tables' => $backup->tables === null ? null : array_map(static fn (array $table): string => ($table['schema'] !== null ? $table['schema'].'.' : '').$table['name'], $backup->tables),
            'content' => $backup->content->value,
            'kind' => $backup->kind->value,
        ];
    }

    /**
     * The database and the tables must be in the connection's metadata.
     *
     * @throws ValidationException|DatabaseDriverException
     */
    public function assertNames(ConnectionProfile $profile, BackupRequest $request): void
    {
        $config = $this->configs->fromProfile($profile);
        $databases = array_map(static fn ($database): string => $database->name, $this->connections->connection($config)->getDatabases());
        if (! in_array($request->database, $databases, true)) {
            throw ValidationException::withMessages(['database' => [sprintf('Database %s does not exist on this connection.', $request->database)]]);
        }

        if ($request->tables === []) {
            return;
        }

        $driver = $this->connections->connection($config, $request->database);
        $bySchema = [];
        foreach ($request->tables as $table) {
            $bySchema[$table->schema ?? ''][] = $table->name;
        }

        try {
            foreach ($bySchema as $schema => $names) {
                $known = array_map(static fn ($table): string => $table->name, $driver->getTables($request->database, $schema === '' ? null : $schema));
                BackupStrategyFactory::validateNames($known, $request->database, $names);
            }
        } catch (BackupFailedException $exception) {
            throw ValidationException::withMessages(['tables' => [$exception->getMessage()]]);
        }
    }
}
