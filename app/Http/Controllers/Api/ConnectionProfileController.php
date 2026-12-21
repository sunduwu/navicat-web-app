<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Presenters\ConnectionProfilePresenter;
use App\Http\Requests\Connections\SaveConnectionProfileRequest;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Access\ConnectionAccess;
use App\Services\Database\ConnectionProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * CRUD for the authenticated user's saved connections. Route model binding only
 * resolves profiles owned by the user (others are 404); the policy then checks the
 * permission for the action.
 */
class ConnectionProfileController extends Controller
{
    public function __construct(
        private readonly ConnectionProfileService $profiles,
        private readonly ConnectionProfilePresenter $presenter,
    ) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', ConnectionProfile::class);
        $user = $this->user($request);

        $profiles = app(ConnectionAccess::class)->accessible($user)
            ->with('user')
            ->orderByRaw('folder IS NULL, folder')
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $this->presenter->collection($user, $profiles)]);
    }

    public function show(Request $request, ConnectionProfile $connection): JsonResponse
    {
        Gate::authorize('view', $connection);

        return response()->json(['data' => $this->presenter->present($this->user($request), $connection)]);
    }

    public function store(SaveConnectionProfileRequest $request): JsonResponse
    {
        Gate::authorize('create', ConnectionProfile::class);
        $user = $this->user($request);

        $profile = $this->profiles->create($user, $request->profileAttributes(), $request->password(), $request->certificateChanges(), $request->sshChanges(), $request->trustedFingerprint());

        return response()->json(['data' => $this->presenter->present($user, $profile)], 201);
    }

    public function update(SaveConnectionProfileRequest $request, ConnectionProfile $connection): JsonResponse
    {
        Gate::authorize('update', $connection);
        $user = $this->user($request);

        $newPassword = $request->password();
        $replace = $newPassword !== null || $request->clearsPassword();

        $profile = $this->profiles->update($user, $connection, $request->profileAttributes(), $replace, $newPassword, $request->certificateChanges(), $request->sshChanges(), $request->trustedFingerprint());

        return response()->json(['data' => $this->presenter->present($user, $profile)]);
    }

    public function forgetHostKey(Request $request, ConnectionProfile $connection): JsonResponse
    {
        Gate::authorize('update', $connection);
        $user = $this->user($request);

        $profile = $this->profiles->forgetHostKey($user, $connection);

        return response()->json(['data' => $this->presenter->present($user, $profile)]);
    }

    public function duplicate(Request $request, ConnectionProfile $connection): JsonResponse
    {
        Gate::authorize('duplicate', $connection);
        $user = $this->user($request);

        $copy = $this->profiles->duplicate($user, $connection);

        return response()->json(['data' => $this->presenter->present($user, $copy)], 201);
    }

    public function destroy(Request $request, ConnectionProfile $connection): JsonResponse
    {
        Gate::authorize('delete', $connection);

        $this->profiles->delete($this->user($request), $connection);

        return response()->json(null, 204);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
