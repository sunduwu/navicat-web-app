<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Data\Backup\BackupContext;
use App\Data\Backup\BackupLimits;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupContent;
use App\Enums\Backup\BackupKind;
use App\Enums\Backup\BackupStatus;
use App\Enums\DatabaseObjectType;
use App\Enums\DatabaseType;
use App\Enums\Permission;
use App\Exceptions\Backup\BackupFailedException;
use App\Exceptions\Database\DatabaseDriverException;
use App\Models\BackupSchedule;
use App\Models\DatabaseBackup;
use App\Services\Audit\AuditLogger;
use App\Services\Database\ConnectionConfigFactory;
use App\Services\Database\DatabaseConnectionManager;
use Illuminate\Support\Facades\Gate;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs one queued backup in the worker (Phase 9B): re-checks that its creator may still
 * back the connection up, writes the file through the engine's strategy, and records the
 * outcome. A failed or stopped backup leaves no file behind.
 */
class BackupRunner
{
    /** A running backup that was silent this long lost its worker. */
    public const STALL_SECONDS = 600;

    public const WORKER_STOPPED = 'The worker stopped while this backup was running.';

    public function __construct(
        private readonly BackupStrategyFactory $strategies,
        private readonly BackupTools $tools,
        private readonly DatabaseConnectionManager $connections,
        private readonly ConnectionConfigFactory $configs,
        private readonly BackupStorage $storage,
        private readonly BackupLimits $limits,
        private readonly AuditLogger $audit,
        private readonly BackupLocks $locks,
        private readonly LoggerInterface $logger,
    ) {}

    public function run(string $backupId): void
    {
        $backup = DatabaseBackup::query()->find($backupId);
        if ($backup === null || $backup->status !== BackupStatus::Queued) {
            return;
        }

        $lock = $this->locks->lock(BackupLocks::backupKey($backup->connection_profile_id, $backup->database), $this->limits->timeoutSeconds + 600);
        if (! $lock->get()) {
            $this->fail($backup, 'already_running', sprintf('A backup of %s is already running.', $backup->database));

            return;
        }

        $configId = null;
        $started = microtime(true);
        try {
            $profile = $backup->connectionProfile;
            $creator = $backup->creator;
            if ($profile === null) {
                throw new BackupFailedException('connection_deleted', 'The connection was deleted.');
            }
            if (! $creator->is_active || Gate::forUser($creator)->denies(Permission::BackupDatabases->value, $profile)) {
                throw new BackupFailedException('not_allowed', 'You no longer may back up this connection.');
            }

            if (DatabaseBackup::query()->whereKey($backup->id)->where('status', BackupStatus::Queued->value)
                ->update(['status' => BackupStatus::Running->value, 'started_at' => now(), 'heartbeat_at' => now()]) === 0) {
                return;
            }
            $backup->refresh();

            $config = $this->configs->fromProfile($profile);
            $configId = $config->id;
            $strategy = $this->strategies->for($backup->engine);
            $serverVersion = $this->connections->connection($config, $backup->database)->serverVersion();
            $backup->forceFill(['server_version' => $serverVersion === null ? null : mb_substr($serverVersion, 0, 128)])->save();

            $progress = $this->progress($backup);
            $part = $this->storage->begin($backup, BackupStorage::extension($backup->engine, $backup->content, $backup->isWholeDatabase()));
            $tables = array_map(static fn (array $table): TableReference => new TableReference($table['name'], $table['schema'] ?? null), $backup->tables ?? []);

            if ($backup->content === BackupContent::Data && $backup->isWholeDatabase()) {
                $backup->forceFill(['covered_tables' => $this->coveredTables($config, $backup->database, $backup->engine)])->save();
            }

            $strategy->backup(new BackupContext($config, $backup->database, $tables, $backup->content, $serverVersion), $part, $progress);
            $this->storage->commit($backup);

            $tool = $strategy->tool();
            $backup->forceFill([
                'status' => BackupStatus::Completed,
                'finished_at' => now(),
                'phase' => null,
                'current_object' => null,
                'tool' => $tool->value ?? 'built-in',
                'tool_version' => $tool === null ? null : $this->tools->version($tool),
                'expires_at' => match ($backup->kind) {
                    BackupKind::Safety => now()->addDays($this->limits->safetyDays),
                    BackupKind::Scheduled => $backup->schedule?->keep_days === null ? null : now()->addDays($backup->schedule->keep_days),
                    BackupKind::Manual => null,
                },
            ])->save();

            $this->scheduleResult($backup);
            $this->audit->record('backup.completed', $creator, BackupService::context($backup) + ['bytes' => $backup->bytes, 'duration_ms' => (int) ((microtime(true) - $started) * 1000)]);
        } catch (BackupStopped $stopped) {
            $stopped->reason === 'cancelled'
                ? $this->end($backup, BackupStatus::Cancelled, 'cancelled', 'Cancelled.', 'backup.cancelled')
                : $this->fail($backup, 'timeout', $stopped->getMessage());
        } catch (BackupFailedException $exception) {
            $this->fail($backup, $exception->errorCode(), $exception->getMessage());
        } catch (DatabaseDriverException $exception) {
            // Driver messages are already safe to show (sanitized by the manager).
            $this->fail($backup, $exception->errorCode(), $exception->getMessage());
        } catch (Throwable $exception) {
            $this->logger->error('A backup failed unexpectedly.', ['backup' => $backup->id, 'exception' => $exception::class]);
            $this->fail($backup, 'internal', 'The backup failed unexpectedly. See the server log.');
        } finally {
            $lock->release();
            if ($configId !== null) {
                $this->connections->disconnect($configId);
            }
        }
    }

    /**
     * Fails running backups whose worker is gone (no heartbeat for STALL_SECONDS).
     */
    public function failStalled(): int
    {
        $failed = 0;
        foreach (DatabaseBackup::query()->where('status', BackupStatus::Running->value)
            ->where(static fn ($query) => $query->where('heartbeat_at', '<', now()->subSeconds(self::STALL_SECONDS))->orWhereNull('heartbeat_at'))
            ->get() as $backup) {
            $failed += $this->abandon($backup) ? 1 : 0;
        }

        return $failed;
    }

    /**
     * The tables of a whole database, in every user schema: what a data-only backup holds,
     * and so what a restore over the original empties first.
     *
     * @return list<array{schema: string|null, name: string}>
     */
    private function coveredTables(ConnectionConfig $config, string $database, DatabaseType $type): array
    {
        $driver = $this->connections->connection($config, $database);
        $schemas = $type->supportsSchemas()
            ? array_values(array_map(static fn ($schema): string => $schema->name, array_filter($driver->getSchemas($database), static fn ($schema): bool => ! $schema->isSystem)))
            : [null];

        $tables = [];
        foreach ($schemas as $schema) {
            foreach ($driver->getTables($database, $schema) as $table) {
                if ($table->kind === DatabaseObjectType::Table) {
                    $tables[] = ['schema' => $type->supportsSchemas() ? ($table->schema ?? $schema) : null, 'name' => $table->name];
                }
            }
        }

        return $tables;
    }

    /** The schedule shows how its last backup ended. */
    private function scheduleResult(DatabaseBackup $backup): void
    {
        if ($backup->schedule_id !== null) {
            BackupSchedule::query()->whereKey($backup->schedule_id)->update(['last_status' => $backup->status->value]);
        }
    }

    public function abandon(DatabaseBackup $backup): bool
    {
        $ended = $this->fail($backup, 'worker_stopped', self::WORKER_STOPPED);
        if ($ended) {
            // The dead worker's lock would block the next backup of this database for hours.
            $this->locks->forceRelease(BackupLocks::backupKey($backup->connection_profile_id, $backup->database));
        }

        return $ended;
    }

    private function progress(DatabaseBackup $backup): BackupProgress
    {
        return new BackupProgress(
            static function (array $attributes) use ($backup): void {
                DatabaseBackup::query()->whereKey($backup->id)->update($attributes);
            },
            static fn (): bool => DatabaseBackup::query()->whereKey($backup->id)->whereNotNull('cancel_requested_at')->exists(),
            $this->storage,
            microtime(true) + $this->limits->timeoutSeconds,
            null,
            $this->limits->progressSeconds,
            min(0.25, $this->limits->progressSeconds),
        );
    }

    private function fail(DatabaseBackup $backup, string $code, string $message): bool
    {
        return $this->end($backup, BackupStatus::Failed, $code, $message, 'backup.failed');
    }

    private function end(DatabaseBackup $backup, BackupStatus $status, string $code, string $message, string $action): bool
    {
        $ended = DatabaseBackup::query()->whereKey($backup->id)
            ->whereIn('status', [BackupStatus::Queued->value, BackupStatus::Running->value])
            ->update([
                'status' => $status->value,
                'error_code' => $code,
                'error' => mb_substr($message, 0, 2000),
                'finished_at' => now(),
                'phase' => null,
                'current_object' => null,
                'bytes' => 0,
                'checksum' => null,
            ]) > 0;
        if ($ended) {
            // Only a backup that was still pending: a finished one keeps its file.
            $this->storage->discard($backup);
        }
        $backup->refresh();

        if ($ended) {
            $this->scheduleResult($backup);
            $this->audit->record($action, $backup->creator, BackupService::context($backup) + ['error_code' => $code]);
        }

        return $ended;
    }
}
