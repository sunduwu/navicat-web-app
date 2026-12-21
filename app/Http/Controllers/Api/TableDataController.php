<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\Permission;
use App\Exceptions\Database\DatabaseDriverException;
use App\Http\Controllers\Controller;
use App\Http\Presenters\TableDataPresenter;
use App\Http\Requests\Data\RowChangesRequest;
use App\Http\Requests\Data\TableRowsRequest;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Database\TableDataService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Table data viewer: pages of rows, exact counts, and applying edits. Logic lives in
 * TableDataService. Reading needs the "use" policy (structure.view); edits also need
 * records.modify.
 */
class TableDataController extends Controller
{
    public function __construct(
        private readonly TableDataService $data,
        private readonly TableDataPresenter $presenter,
    ) {}

    /**
     * @throws DatabaseDriverException
     */
    public function rows(TableRowsRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->user($request, $connection);
        $page = $this->data->page($user, $connection, $request->table(), $request->dataRequest(), $request->refresh());

        return response()->json(['data' => $this->presenter->page($page)]);
    }

    /**
     * @throws DatabaseDriverException
     */
    public function count(TableRowsRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->user($request, $connection);

        return response()->json(['data' => [
            'total' => $this->data->count($user, $connection, $request->table(), $request->filter(), $request->search()),
        ]]);
    }

    /**
     * @throws DatabaseDriverException
     */
    public function changes(RowChangesRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->user($request, $connection);
        Gate::authorize(Permission::ModifyRecords->value, $connection);

        $result = $this->data->apply($user, $connection, $request->table(), $request->changes(), $request->dryRun());

        if (! $result->succeeded) {
            // Everything was rolled back; the client keeps its pending changes.
            return response()->json(['error' => $this->presenter->failure($result)], 422);
        }

        return response()->json(['data' => $this->presenter->changes($result)]);
    }

    private function user(Request $request, ConnectionProfile $connection): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        Gate::authorize('use', $connection);

        return $user;
    }
}
