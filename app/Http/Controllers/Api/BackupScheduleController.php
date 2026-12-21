<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Presenters\BackupPresenter;
use App\Http\Requests\Backup\SaveBackupScheduleRequest;
use App\Models\BackupSchedule;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Backup\BackupScheduleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Phase 9B: backups made daily or weekly.
 */
class BackupScheduleController extends Controller
{
    public function __construct(
        private readonly BackupScheduleService $schedules,
        private readonly BackupPresenter $presenter,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = self::user($request);
        $filters = $request->validate(['connection' => ['nullable', 'integer']]);

        $schedules = BackupSchedule::query()->with(['connectionProfile', 'creator'])
            ->whereIn('connection_profile_id', ConnectionProfile::query()->where('user_id', $user->id)->pluck('id'))
            ->when(isset($filters['connection']), static fn ($query) => $query->where('connection_profile_id', (int) $filters['connection']))
            ->orderBy('id')->get()
            ->filter(static fn (BackupSchedule $schedule): bool => $user->can(Permission::BackupDatabases->value, $schedule->connectionProfile))
            ->map(fn (BackupSchedule $schedule): array => $this->presenter->schedule($schedule))->values();

        return response()->json(['data' => $schedules]);
    }

    public function store(SaveBackupScheduleRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $schedule = $this->schedules->create(self::user($request), $connection, $request->validated());

        return response()->json(['data' => $this->presenter->schedule($schedule->refresh())], 201);
    }

    public function update(SaveBackupScheduleRequest $request, BackupSchedule $backupSchedule): JsonResponse
    {
        $schedule = $this->schedules->update(self::user($request), $backupSchedule, $request->validated());

        return response()->json(['data' => $this->presenter->schedule($schedule->refresh())]);
    }

    public function destroy(Request $request, BackupSchedule $backupSchedule): Response
    {
        $this->schedules->delete(self::user($request), $backupSchedule, $request->boolean('delete_backups'));

        return response()->noContent();
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
