<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ConnectionAccessLevel;
use App\Http\Controllers\Api\ConnectionShareController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Connections\ShareConnectionRequest;
use App\Models\ConnectionProfile;
use App\Models\ConnectionShare;
use App\Models\User;
use App\Services\Access\ConnectionSharing;
use App\Services\Access\UserAdministration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * A user's connections as an administrator sees them (Phase 9A): name, engine, host and
 * shares, never secrets. Administrators change or revoke existing shares and transfer
 * ownership; they cannot open, edit or connect to the connection, nor give themselves
 * (or anyone new) a share from here.
 */
class UserConnectionController extends Controller
{
    public function __construct(
        private readonly UserAdministration $users,
        private readonly ConnectionSharing $sharing,
    ) {}

    public function index(Request $request, User $user): JsonResponse
    {
        $this->users->assertCanManage($this->actor($request), $user);

        $profiles = ConnectionProfile::query()->where('user_id', $user->id)->orderBy('name')->get();

        return response()->json(['data' => $profiles->map(static fn (ConnectionProfile $profile): array => [
            'id' => $profile->id,
            'name' => $profile->name,
            'engine' => $profile->type->label(),
            'type' => $profile->type->value,
            'host' => $profile->host,
            'shares' => array_map(static fn (array $share): array => [
                'userId' => $share['userId'], 'name' => $share['name'], 'access' => $share['access'],
            ], ConnectionShareController::shares($profile)),
        ])->values()->all()]);
    }

    public function updateShare(ShareConnectionRequest $request, User $user, int $profile, int $member): JsonResponse
    {
        $actor = $this->actor($request);
        $this->users->assertCanManage($actor, $user);
        $connection = $this->profile($user, $profile);

        if ($member === $actor->id || ! ConnectionShare::query()->where('connection_profile_id', $connection->id)->where('user_id', $member)->exists()) {
            throw ValidationException::withMessages(['user' => 'Administrators change existing shares of other users only.']);
        }

        $share = $this->sharing->grant($actor, $connection, User::query()->find($member), $request->level());

        return response()->json(['data' => ['userId' => $share->user_id, 'access' => $share->access->value]]);
    }

    public function destroyShare(Request $request, User $user, int $profile, int $member): Response
    {
        $actor = $this->actor($request);
        $this->users->assertCanManage($actor, $user);
        $this->sharing->revoke($actor, $this->profile($user, $profile), $member);

        return response()->noContent();
    }

    public function transfer(Request $request, User $user, int $profile): JsonResponse
    {
        $actor = $this->actor($request);
        $this->users->assertCanManage($actor, $user);
        $connection = $this->profile($user, $profile);
        $to = $request->validate(['to' => ['required', 'integer']])['to'];
        $target = User::query()->find((int) $to);
        if ($target !== null) {
            $this->users->assertCanManage($actor, $target, 'to');
        }

        $this->sharing->transfer($actor, $connection, $target);

        return response()->json(['data' => ['id' => $connection->id, 'ownerId' => $connection->user_id, 'access' => ConnectionAccessLevel::Owner->value]]);
    }

    private function profile(User $owner, int $id): ConnectionProfile
    {
        return ConnectionProfile::query()->whereKey($id)->where('user_id', $owner->id)->firstOrFail();
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
