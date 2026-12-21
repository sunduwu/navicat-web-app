<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Data\Backup\BackupRequest;
use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupContent;
use App\Enums\Backup\BackupKind;
use App\Enums\Backup\BackupStatus;
use App\Enums\Backup\ScheduleFrequency;
use App\Enums\Permission;
use App\Exceptions\Backup\BackupRejectedException;
use App\Exceptions\Database\DatabaseDriverException;
use App\Models\BackupSchedule;
use App\Models\ConnectionProfile;
use App\Models\DatabaseBackup;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Backups made daily or weekly (Phase 9B). A schedule runs as the user who created it
 * (re-checked each time) and moves with the connection when its owner changes.
 */
class BackupScheduleService
{
    /** Days a schedule's backups are kept when the schedule is deleted without them. */
    private const ORPHAN_DAYS = 30;

    public function __construct(
        private readonly BackupService $backups,
        private readonly BackupRetention $retention,
        private readonly BackupStorage $storage,
        private readonly BackupAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException|ValidationException|DatabaseDriverException
     */
    public function create(User $user, ConnectionProfile $profile, array $data): BackupSchedule
    {
        Gate::forUser($user)->authorize(Permission::BackupDatabases->value, $profile);
        $valid = $this->validate($profile, $data);

        $schedule = new BackupSchedule;
        $schedule->forceFill($valid + ['connection_profile_id' => $profile->id, 'created_by' => $user->id])->save();
        $this->audit->record('backup_schedule.created', $user, self::context($schedule));

        return $schedule;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException|ValidationException|DatabaseDriverException
     */
    public function update(User $user, BackupSchedule $schedule, array $data): BackupSchedule
    {
        $profile = $schedule->connectionProfile;
        Gate::forUser($user)->authorize(Permission::BackupDatabases->value, $profile);

        $schedule->forceFill($this->validate($profile, $data + self::fields($schedule)))->save();
        $this->audit->record('backup_schedule.updated', $user, self::context($schedule));

        return $schedule;
    }

    /**
     * @throws AuthorizationException
     */
    public function delete(User $user, BackupSchedule $schedule, bool $deleteBackups): void
    {
        Gate::forUser($user)->authorize(Permission::BackupDatabases->value, $schedule->connectionProfile);

        DB::transaction(function () use ($schedule, $deleteBackups): void {
            foreach (DatabaseBackup::query()->where('schedule_id', $schedule->id)->get() as $backup) {
                if ($deleteBackups && ! $backup->status->isPending() && ! $this->access->isProtected($backup)) {
                    $this->storage->discard($backup);
                    $backup->delete();

                    continue;
                }

                // Kept: they expire like the schedule's backups would have.
                $backup->forceFill([
                    'schedule_id' => null,
                    'expires_at' => $backup->expires_at ?? now()->addDays($schedule->keep_days ?? self::ORPHAN_DAYS),
                ])->save();
            }
            $schedule->delete();
        });

        $this->audit->record('backup_schedule.deleted', $user, self::context($schedule) + ['backups_deleted' => $deleteBackups]);
    }

    /**
     * Starts the backups of every due schedule (backups:run-due). A missed run runs once.
     */
    public function runDue(): int
    {
        $started = 0;
        foreach (BackupSchedule::query()->where('enabled', true)->where('next_run_at', '<=', now())->get() as $schedule) {
            $this->retention->prune($schedule);
            $status = $this->startFor($schedule);
            $started += $status === 'queued' ? 1 : 0;

            $schedule->forceFill([
                'last_run_at' => now(),
                'last_status' => $status,
                'next_run_at' => self::nextRun($schedule),
            ])->save();
        }

        return $started;
    }

    public static function nextRun(BackupSchedule $schedule): CarbonImmutable
    {
        return ScheduleClock::next($schedule->frequency, $schedule->weekday, $schedule->time, CarbonImmutable::now(), (string) config('app.timezone', 'UTC'));
    }

    /**
     * @return array<string, mixed>
     */
    public static function context(BackupSchedule $schedule): array
    {
        return [
            'schedule_id' => $schedule->id,
            'connection_id' => $schedule->connection_profile_id,
            'database' => $schedule->database,
            'frequency' => $schedule->frequency->value,
            'time' => $schedule->time,
            'weekday' => $schedule->weekday,
            'keep_last' => $schedule->keep_last,
            'keep_days' => $schedule->keep_days,
            'enabled' => $schedule->enabled,
        ];
    }

    private function startFor(BackupSchedule $schedule): string
    {
        $creator = $schedule->creator;
        $request = new BackupRequest(
            $schedule->database,
            array_map(static fn (array $table): TableReference => new TableReference($table['name'], $table['schema'] ?? null), $schedule->tables ?? []),
            $schedule->content,
        );

        try {
            if (! $creator->is_active) {
                throw new AuthorizationException('The schedule’s owner is no longer active.');
            }
            $this->backups->start($creator, $schedule->connectionProfile, $request, BackupKind::Scheduled, $schedule);

            return 'queued';
        } catch (AuthorizationException $exception) {
            $reason = $exception->getMessage() !== '' && $exception->getMessage() !== 'This action is unauthorized.' ? $exception->getMessage() : 'The schedule’s owner may no longer back up this connection.';
        } catch (ValidationException $exception) {
            $reason = (string) collect($exception->errors())->flatten()->first();
        } catch (BackupRejectedException|DatabaseDriverException $exception) {
            $reason = $exception->getMessage();
        }

        $skipped = new DatabaseBackup;
        $skipped->forceFill([
            'connection_profile_id' => $schedule->connection_profile_id,
            'connection_name' => $schedule->connectionProfile->name,
            'created_by' => $schedule->created_by,
            'schedule_id' => $schedule->id,
            'engine' => $schedule->connectionProfile->type,
            'database' => $schedule->database,
            'tables' => $schedule->tables,
            'content' => $schedule->content,
            'kind' => BackupKind::Scheduled,
            'status' => BackupStatus::Failed,
            'error_code' => 'skipped',
            'error' => 'Skipped: '.$reason,
            'finished_at' => now(),
        ])->save();
        $this->audit->record('backup.failed', $creator, BackupService::context($skipped) + ['error_code' => 'skipped']);

        return 'skipped';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException|DatabaseDriverException
     */
    private function validate(ConnectionProfile $profile, array $data): array
    {
        $valid = Validator::make($data, [
            'database' => ['required', 'string', 'max:255'],
            'tables' => ['nullable', 'array', 'max:500'],
            'tables.*.schema' => ['nullable', 'string', 'max:255'],
            'tables.*.name' => ['required', 'string', 'max:255'],
            'content' => ['required', Rule::enum(BackupContent::class)],
            'frequency' => ['required', Rule::enum(ScheduleFrequency::class)],
            'weekday' => ['nullable', 'required_if:frequency,weekly', 'integer', 'between:1,7'],
            'time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'keep_last' => ['nullable', 'required_without:keep_days', 'integer', 'between:1,365'],
            'keep_days' => ['nullable', 'integer', 'between:1,3650'],
            'enabled' => ['sometimes', 'boolean'],
        ], [
            'keep_last.required_without' => 'Keep the last few backups, or keep them for some days (or both).',
            'weekday.required_if' => 'Choose the day of the week.',
            'time.regex' => 'Use a time like 02:30.',
        ])->validate();

        $tables = array_values(array_map(static fn (array $table): array => ['schema' => $table['schema'] ?? null, 'name' => (string) $table['name']], $valid['tables'] ?? []));
        $this->backups->assertNames($profile, new BackupRequest(
            (string) $valid['database'],
            array_map(static fn (array $table): TableReference => new TableReference($table['name'], $table['schema']), $tables),
            BackupContent::from((string) $valid['content']),
        ));

        $frequency = ScheduleFrequency::from((string) $valid['frequency']);
        $schedule = [
            'database' => (string) $valid['database'],
            'tables' => $tables === [] ? null : $tables,
            'content' => BackupContent::from((string) $valid['content']),
            'frequency' => $frequency,
            'weekday' => $frequency === ScheduleFrequency::Weekly ? (int) $valid['weekday'] : null,
            'time' => (string) $valid['time'],
            'keep_last' => isset($valid['keep_last']) ? (int) $valid['keep_last'] : null,
            'keep_days' => isset($valid['keep_days']) ? (int) $valid['keep_days'] : null,
            'enabled' => (bool) ($valid['enabled'] ?? true),
        ];
        $schedule['next_run_at'] = ScheduleClock::next($frequency, $schedule['weekday'], $schedule['time'], CarbonImmutable::now(), (string) config('app.timezone', 'UTC'));

        return $schedule;
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(BackupSchedule $schedule): array
    {
        return [
            'database' => $schedule->database,
            'tables' => $schedule->tables,
            'content' => $schedule->content->value,
            'frequency' => $schedule->frequency->value,
            'weekday' => $schedule->weekday,
            'time' => $schedule->time,
            'keep_last' => $schedule->keep_last,
            'keep_days' => $schedule->keep_days,
            'enabled' => $schedule->enabled,
        ];
    }
}
