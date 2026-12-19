<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\Database\DatabaseDriverException;
use App\Http\Controllers\Controller;
use App\Http\Presenters\ConnectionProfilePresenter;
use App\Http\Requests\Connections\TestConnectionSettingsRequest;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Database\ConnectionProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Test, connect, disconnect and reconnect saved connections, and test unsaved settings.
 *
 * Connection failures raised by connect/reconnect are DatabaseDriverExceptions with
 * sanitized messages; bootstrap/app.php renders them as {"error": {code, message}}.
 * A failed *test* is a normal outcome and returns 200 with success=false.
 */
class ConnectionSessionController extends Controller
{
    public function __construct(
        private readonly ConnectionProfileService $profiles,
        private readonly ConnectionProfilePresenter $presenter,
    ) {}

    public function test(Request $request, ConnectionProfile $connection): JsonResponse
    {
        Gate::authorize('use', $connection);

        $result = $this->profiles->test($this->user($request), $connection);

        return response()->json(['data' => $this->presenter->testResult($result)]);
    }

    public function testSettings(TestConnectionSettingsRequest $request): JsonResponse
    {
        Gate::authorize('create', ConnectionProfile::class);
        $user = $this->user($request);

        $existing = null;

        if ($request->filled('connection_id')) {
            $existing = ConnectionProfile::query()
                ->whereKey((int) $request->validated('connection_id'))
                ->where('user_id', $user->id)
                ->firstOrFail();
            Gate::authorize('update', $existing);
        }

        $result = $this->profiles->testSettings($user, $request->settings(), $request->password(), $existing, $request->certificateChanges(), $request->sshChanges(), $request->trustedFingerprint());

        return response()->json(['data' => $this->presenter->testResult($result)]);
    }

    /**
     * @throws DatabaseDriverException
     */
    public function connect(Request $request, ConnectionProfile $connection): JsonResponse
    {
        Gate::authorize('use', $connection);
        $user = $this->user($request);

        $this->profiles->connect($user, $connection);

        return response()->json(['data' => $this->presenter->present($user, $connection)]);
    }

    /**
     * @throws DatabaseDriverException
     */
    public function reconnect(Request $request, ConnectionProfile $connection): JsonResponse
    {
        Gate::authorize('use', $connection);
        $user = $this->user($request);

        $this->profiles->reconnect($user, $connection);

        return response()->json(['data' => $this->presenter->present($user, $connection)]);
    }

    public function disconnect(Request $request, ConnectionProfile $connection): JsonResponse
    {
        Gate::authorize('use', $connection);
        $user = $this->user($request);

        $this->profiles->disconnect($user, $connection);

        return response()->json(['data' => $this->presenter->present($user, $connection)]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
