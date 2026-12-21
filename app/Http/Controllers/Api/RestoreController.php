<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Data\Backup\RestoreRequest;
use App\Enums\Backup\RestoreMode;
use App\Http\Controllers\Controller;
use App\Http\Presenters\BackupPresenter;
use App\Http\Requests\Backup\StartRestoreRequest;
use App\Models\DatabaseBackup;
use App\Models\DatabaseRestore;
use App\Models\User;
use App\Services\Access\ConnectionAccess;
use App\Services\Backup\RestoreService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Phase 9B: restoring a backup, and the user's own restores.
 */
class RestoreController extends Controller
{
    public function __construct(
        private readonly RestoreService $restores,
        private readonly ConnectionAccess $connections,
        private readonly BackupPresenter $presenter,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $restores = DatabaseRestore::query()->with('backup')->where('created_by', self::user($request)->id)
            ->latest()->orderByDesc('id')->limit(50)->get()
            ->map(fn (DatabaseRestore $restore): array => $this->presenter->restore($restore))->values();

        return response()->json(['data' => $restores]);
    }

    public function store(StartRestoreRequest $request, DatabaseBackup $backup): JsonResponse
    {
        $user = self::user($request);
        $target = $this->connections->accessible($user)->whereKey((int) $request->validated('connection'))->first();
        if ($target === null) {
            throw ValidationException::withMessages(['connection' => ['Choose a connection you can use.']]);
        }

        $restore = $this->restores->start($user, $backup, new RestoreRequest(
            $target,
            RestoreMode::from((string) $request->validated('mode')),
            (string) $request->validated('database'),
            $request->validated('confirmation'),
            (bool) $request->validated('keep_owners'),
        ));

        return response()->json(['data' => $this->presenter->restore($restore->refresh())], 201);
    }

    public function cancel(Request $request, DatabaseRestore $restore): JsonResponse
    {
        return response()->json(['data' => $this->presenter->restore($this->restores->cancel(self::user($request), $restore))]);
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
