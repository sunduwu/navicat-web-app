<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Presenters\QueryPresenter;
use App\Http\Requests\Query\RunQueryRequest;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Database\QueryExecutionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * SQL editor: run a script, cancel a run. Logic lives in QueryExecutionService.
 */
class QueryController extends Controller
{
    public function __construct(
        private readonly QueryExecutionService $queries,
        private readonly QueryPresenter $presenter,
    ) {}

    public function run(RunQueryRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->authorize($request, $connection);

        return response()->json(['data' => $this->presenter->run($this->queries->run($user, $connection, $request->script()))]);
    }

    public function cancel(Request $request, ConnectionProfile $connection, string $run): JsonResponse
    {
        $user = $this->authorize($request, $connection);

        return response()->json(['data' => ['interrupted' => $this->queries->cancel($user, $connection, strtolower($run))]], 202);
    }

    private function authorize(Request $request, ConnectionProfile $connection): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        Gate::authorize('use', $connection);
        Gate::authorize(Permission::ExecuteSql->value, $connection);

        return $user;
    }
}
