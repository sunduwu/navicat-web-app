<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Connections\ShareConnectionRequest;
use App\Models\ConnectionProfile;
use App\Models\ConnectionShare;
use App\Models\User;
use App\Services\Access\ConnectionSharing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The owner's sharing of a saved connection (Phase 9A). Shared users never reach this.
 */
class ConnectionShareController extends Controller
{
    private const CANDIDATES = 20;

    public function __construct(private readonly ConnectionSharing $sharing) {}

    public function index(ConnectionProfile $connection): JsonResponse
    {
        Gate::authorize('share', $connection);

        return response()->json(['data' => self::shares($connection)]);
    }

    public function candidates(Request $request, ConnectionProfile $connection): JsonResponse
    {
        Gate::authorize('share', $connection);
        $q = trim($request->string('q')->limit(100, '')->toString());

        $users = User::query()
            ->where('is_active', true)
            ->whereKeyNot($connection->user_id)
            ->when($q !== '', static fn ($query) => $query->where(static fn ($query) => $query
                ->where('name', 'like', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('email', 'like', '%'.addcslashes($q, '%_\\').'%')))
            ->orderBy('name')
            ->limit(self::CANDIDATES)
            ->get(['id', 'name', 'email']);

        return response()->json(['data' => $users->map(static fn (User $user): array => [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email,
        ])->values()->all()]);
    }

    public function update(ShareConnectionRequest $request, ConnectionProfile $connection, int $user): JsonResponse
    {
        Gate::authorize('share', $connection);
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        $share = $this->sharing->grant($actor, $connection, User::query()->find($user), $request->level());

        return response()->json(['data' => self::share($share->load('user'))]);
    }

    public function destroy(Request $request, ConnectionProfile $connection, int $user): Response
    {
        Gate::authorize('share', $connection);
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        $this->sharing->revoke($actor, $connection, $user);

        return response()->noContent();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function shares(ConnectionProfile $connection): array
    {
        return array_values($connection->shares()->with('user')->orderBy('id')->get()
            ->map(static fn (ConnectionShare $share): array => self::share($share))->all());
    }

    /**
     * @return array<string, mixed>
     */
    private static function share(ConnectionShare $share): array
    {
        return [
            'userId' => $share->user_id,
            'name' => $share->user->name,
            'email' => $share->user->email,
            'active' => $share->user->is_active,
            'access' => $share->access->value,
            'grantedAt' => $share->created_at?->toAtomString(),
        ];
    }
}
