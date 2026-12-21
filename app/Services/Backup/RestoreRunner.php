<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Data\Backup\BackupLimits;
use App\Data\Backup\BackupRequest;
use App\Data\Backup\RestoreContext;
use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupContent;
use App\Enums\Backup\BackupKind;
use App\Enums\Backup\BackupStatus;
use App\Enums\Backup\RestoreMode;
use App\Enums\Backup\RestoreStatus;
use App\Enums\Permission;
use App\Exceptions\Backup\BackupFailedException;
use App\Exceptions\Backup\BackupRejectedException;
use App\Exceptions\Database\DatabaseDriverException;
use App\Models\ConnectionProfile;
use App\Models\ConnectionShare;
use App\Models\DatabaseBackup;
use App\Models\DatabaseRestore;
use App\Services\Audit\AuditLogger;
use App\Services\Database\ConnectionConfigFactory;
use App\Services\Database\DatabaseConnectionManager;
use App\Services\Database\MetadataCache;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs one queued restore in the worker (Phase 9B). Into the original database it first
 * takes a safety backup of what it will touch, in the same job, and changes nothing
 * unless that backup completed.
 */
class RestoreRunner
{
    public const WORKER_STOPPED = 'The worker stopped while this restore was running. The database may be partly restored.';

    private const UNCHANGED = ' The database was not changed.';

    public function __construct(
        private readonly BackupService $backups,
        private readonly BackupRunner $backupRunner,
        private readonly BackupAccess $access,
        private readonly BackupStrategyFactory $strategies,
        private readonly DatabaseConnectionManager $connections,
        private readonly ConnectionConfigFactory $configs,
        private readonly BackupStorage $storage,
        private readonly BackupLimits $limits,
        private readonly MetadataCache $metadata,
        private readonly AuditLogger $audit,
        private readonly BackupLocks $locks,
        private readonly LoggerInterface $logger,
    ) {}

    public function run(string $restoreId): void
    {
        $restore = DatabaseRestore::query()->find($restoreId);
        if ($restore === null || $restore->status !== RestoreStatus::Queued) {
            return;
        }

        $lock = $this->locks->lock(BackupLocks::restoreKey($restore->target_connection_id, $restore->target_database), 2 * $this->limits->timeoutSeconds + 600);
        if (! $lock->get()) {
            $this->end($restore, RestoreStatus::Failed, 'already_running', sprintf('A restore into %s is already running.', $restore->target_database).self::UNCHANGED);

            return;
        }

        $configId = null;
        $changing = false;
        try {
            $backup = $restore->backup;
            $target = $restore->targetConnection;
            $creator = $restore->creator;
            if ($target === null) {
                throw new BackupFailedException('connection_deleted', 'The connection was deleted.'.self::UNCHANGED);
            }
            if (! $creator->is_active || ! $this->access->canRestoreFrom($creator, $backup) || Gate::forUser($creator)->denies(Permission::RestoreDatabases->value, $target)) {
                throw new BackupFailedException('not_allowed', 'You no longer may restore this backup into this connection.'.self::UNCHANGED);
            }
            if (! $this->storage->verify($backup)) {
                throw new BackupFailedException('backup_damaged', 'This backup file is damaged or missing.'.self::UNCHANGED);
            }

            if (DatabaseRestore::query()->whereKey($restore->id)->where('status', RestoreStatus::Queued->value)
                ->update(['status' => RestoreStatus::Running->value, 'started_at' => now(), 'heartbeat_at' => now()]) === 0) {
                return;
            }
            $restore->refresh();

            $config = $this->configs->fromProfile($target);
            $configId = $config->id;
            $strategy = $this->strategies->for($target->type);
            $progress = $this->progress($restore);
            $tables = array_map(static fn (array $table): TableReference => new TableReference($table['name'], $table['schema'] ?? null), $backup->tables ?? []);
            $original = $restore->mode === RestoreMode::Original;

            if ($original) {
                $progress->phase('safety_backup');
                $this->safetyBackup($restore, $target, $backup->tables === null ? [] : $tables);
                $this->stopIfCancelled($restore);

                $changing = true;
                if ($backup->content === BackupContent::Data) {
                    $progress->phase('emptying');
                    $strategy->emptyTables($config, $restore->target_database, $tables !== [] ? $tables : self::covered($backup));
                }
            } else {
                $progress->phase('creating');
                $strategy->createDatabase($config, $restore->target_database);
                $changing = true;
            }

            $outcome = $strategy->restore(
                new RestoreContext($config, $restore->target_database, $backup->content, $tables, $restore->keep_owners, $backup->engine, $original),
                $this->storage->path($backup),
                $progress,
            );
            $this->flushMetadata($restore);

            $warnings = [...($restore->warnings ?? []), ...$outcome->warnings];
            $this->end($restore, $outcome->warnings === [] ? RestoreStatus::Completed : RestoreStatus::CompletedWithWarnings, null, null, $warnings);
        } catch (BackupStopped $stopped) {
            $stopped->reason === 'cancelled'
                ? $this->end($restore, RestoreStatus::Cancelled, 'cancelled', $changing ? 'Cancelled. The database may be partly restored.'.$this->wayBack($restore) : 'Cancelled.'.self::UNCHANGED)
                : $this->end($restore, RestoreStatus::Failed, 'timeout', $stopped->getMessage().($changing ? $this->wayBack($restore) : self::UNCHANGED));
        } catch (BackupFailedException|DatabaseDriverException $exception) {
            $this->end($restore, RestoreStatus::Failed, $exception->errorCode(), $exception->getMessage().($changing ? $this->wayBack($restore) : ''));
        } catch (Throwable $exception) {
            $this->logger->error('A restore failed unexpectedly.', ['restore' => $restore->id, 'exception' => $exception::class]);
            $this->end($restore, RestoreStatus::Failed, 'internal', 'The restore failed unexpectedly. See the server log.'.($changing ? $this->wayBack($restore) : self::UNCHANGED));
        } finally {
            $lock->release();
            if ($configId !== null) {
                $this->connections->disconnect($configId);
            }
        }
    }

    public function failStalled(): int
    {
        $failed = 0;
        foreach (DatabaseRestore::query()->where('status', RestoreStatus::Running->value)
            ->where(static fn ($query) => $query->where('heartbeat_at', '<', now()->subSeconds(BackupRunner::STALL_SECONDS))->orWhereNull('heartbeat_at'))
            ->get() as $restore) {
            // A safety backup still running is the worker's sign of life.
            if ($restore->safety_backup_id !== null && DatabaseBackup::query()->whereKey($restore->safety_backup_id)->where('status', BackupStatus::Running->value)->exists()) {
                continue;
            }
            $failed += $this->abandon($restore) ? 1 : 0;
        }

        return $failed;
    }

    public function abandon(DatabaseRestore $restore): bool
    {
        $ended = $this->end($restore, RestoreStatus::Failed, 'worker_stopped', self::WORKER_STOPPED.$this->wayBack($restore));
        if ($ended) {
            // The dead worker's lock would block the next restore into this database for hours.
            $this->locks->forceRelease(BackupLocks::restoreKey($restore->target_connection_id, $restore->target_database));
        }

        return $ended;
    }

    /**
     * Takes the safety backup of the restore's database (the backup's tables, or all of
     * it), structure and data, as the restore's creator, and waits for it.
     *
     * @param  list<TableReference>  $tables
     *
     * @throws BackupFailedException|BackupStopped
     */
    private function safetyBackup(DatabaseRestore $restore, ConnectionProfile $target, array $tables): void
    {
        try {
            $safety = $this->backups->start($restore->creator, $target, new BackupRequest($restore->target_database, $tables, BackupContent::Both), BackupKind::Safety, null, false);
        } catch (AuthorizationException) {
            throw new BackupFailedException('safety_backup_failed', 'The safety backup failed: you may not back up this connection.'.self::UNCHANGED);
        } catch (ValidationException $exception) {
            throw new BackupFailedException('safety_backup_failed', 'The safety backup failed: '.rtrim((string) collect($exception->errors())->flatten()->first(), '.').'.'.self::UNCHANGED);
        } catch (BackupRejectedException|DatabaseDriverException $exception) {
            throw new BackupFailedException('safety_backup_failed', 'The safety backup failed: '.rtrim($exception->getMessage(), '.').'.'.self::UNCHANGED);
        }

        $restore->forceFill(['safety_backup_id' => $safety->id])->save();
        $this->backupRunner->run($safety->id);
        $safety->refresh();

        if ($safety->status === BackupStatus::Cancelled) {
            throw new BackupStopped('cancelled');
        }
        if ($safety->status !== BackupStatus::Completed) {
            throw new BackupFailedException('safety_backup_failed', 'The safety backup failed: '.rtrim((string) $safety->error, '.').'.'.self::UNCHANGED);
        }
    }

    private function stopIfCancelled(DatabaseRestore $restore): void
    {
        if (DatabaseRestore::query()->whereKey($restore->id)->whereNotNull('cancel_requested_at')->exists()) {
            throw new BackupStopped('cancelled');
        }
    }

    /**
     * @return list<TableReference>
     */
    private static function covered(DatabaseBackup $backup): array
    {
        if ($backup->covered_tables === null) {
            throw new BackupFailedException('no_table_list', 'This data-only backup does not list the tables it holds, so it cannot be restored over the original database.');
        }

        return array_map(static fn (array $table): TableReference => new TableReference($table['name'], $table['schema'] ?? null), $backup->covered_tables);
    }

    private function wayBack(DatabaseRestore $restore): string
    {
        $safety = $restore->safety_backup_id === null ? null : DatabaseBackup::query()->find($restore->safety_backup_id);

        return $safety !== null && $safety->status === BackupStatus::Completed
            ? sprintf(' Restore from the safety backup of %s to go back.', $safety->finished_at?->format('Y-m-d H:i') ?? $safety->created_at->format('Y-m-d H:i'))
            : '';
    }

    private function flushMetadata(DatabaseRestore $restore): void
    {
        $target = $restore->targetConnection;
        if ($target === null) {
            return;
        }

        $users = [$target->user_id, $restore->created_by, ...ConnectionShare::query()->where('connection_profile_id', $target->id)->pluck('user_id')->all()];
        foreach (array_unique($users) as $userId) {
            $this->metadata->flush((int) $userId, $target->id);
        }
    }

    private function progress(DatabaseRestore $restore): BackupProgress
    {
        return new BackupProgress(
            static function (array $attributes) use ($restore): void {
                DatabaseRestore::query()->whereKey($restore->id)->update($attributes);
            },
            static fn (): bool => DatabaseRestore::query()->whereKey($restore->id)->whereNotNull('cancel_requested_at')->exists(),
            null,
            microtime(true) + 2 * $this->limits->timeoutSeconds,
            null,
            $this->limits->progressSeconds,
        );
    }

    /**
     * @param  list<string>|null  $warnings
     */
    private function end(DatabaseRestore $restore, RestoreStatus $status, ?string $code, ?string $message, ?array $warnings = null): bool
    {
        $ended = DatabaseRestore::query()->whereKey($restore->id)
            ->whereIn('status', [RestoreStatus::Queued->value, RestoreStatus::Running->value])
            ->update([
                'status' => $status->value,
                'error_code' => $code,
                'error' => $message === null ? null : mb_substr($message, 0, 2000),
                'warnings' => $warnings === null ? ($restore->warnings === null ? null : json_encode($restore->warnings)) : ($warnings === [] ? null : json_encode(array_slice($warnings, 0, 50))),
                'finished_at' => now(),
                'phase' => null,
                'current_object' => null,
            ]) > 0;
        $restore->refresh();

        if ($ended) {
            $action = match ($status) {
                RestoreStatus::Completed, RestoreStatus::CompletedWithWarnings => 'restore.completed',
                RestoreStatus::Cancelled => 'restore.cancelled',
                default => 'restore.failed',
            };
            $this->audit->record($action, $restore->creator, RestoreService::context($restore) + ['status' => $status->value, 'error_code' => $code]);
        }

        return $ended;
    }
}
