<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Presenters\ServerMonitorPresenter;
use App\Http\Requests\Monitor\KillSessionRequest;
use App\Http\Requests\Monitor\StopQueryRequest;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Database\ConnectionJobs;
use App\Services\Database\ServerMonitorService;
use App\Services\Export\ExportWorkerMonitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The server monitor of one connection. Logic lives in ServerMonitorService.
 */
class ServerMonitorController extends Controller
{
    public function __construct(
        private readonly ServerMonitorService $monitor,
        private readonly ServerMonitorPresenter $presenter,
    ) {}

    public function processes(Request $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->authorize($request, $connection);

        return response()->json(['data' => $this->presenter->processes(
            $this->monitor->sessions($user, $connection),
            Gate::allows(Permission::KillSessions->value, $connection),
        )]);
    }

    public function status(Request $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->authorize($request, $connection);
        $status = $this->monitor->status($user, $connection);

        return response()->json(['data' => $this->presenter->status($status, (int) now()->getTimestampMs())]);
    }

    public function variables(Request $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->authorize($request, $connection);

        return response()->json(['data' => $this->presenter->variables($this->monitor->variables($user, $connection))]);
    }

    public function jobs(Request $request, ConnectionProfile $connection, ConnectionJobs $jobs, ExportWorkerMonitor $worker): JsonResponse
    {
        $this->authorize($request, $connection);

        return response()->json(['data' => ['jobs' => $jobs->pending($connection), 'worker' => $worker->state()]]);
    }

    public function stop(StopQueryRequest $request, ConnectionProfile $connection): Response
    {
        $user = $this->authorize($request, $connection, Permission::KillSessions);
        $this->monitor->stopQuery($user, $connection, $request->sessionId(), $request->fingerprint());

        return response()->noContent();
    }

    public function kill(KillSessionRequest $request, ConnectionProfile $connection): Response
    {
        $user = $this->authorize($request, $connection, Permission::KillSessions);
        $this->monitor->kill($user, $connection, $request->sessionId(), $request->identity());

        return response()->noContent();
    }

    private function authorize(Request $request, ConnectionProfile $connection, ?Permission $also = null): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        Gate::authorize('use', $connection);
        Gate::authorize(Permission::MonitorServers->value, $connection);

        if ($also !== null) {
            Gate::authorize($also->value, $connection);
        }

        return $user;
    }
}
