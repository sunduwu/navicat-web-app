<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Data\Database\Objects\ObjectReference;
use App\Data\Database\Schema\SchemaApplyResult;
use App\Enums\DatabaseObjectType;
use App\Enums\ObjectAction;
use App\Enums\Permission;
use App\Exceptions\Database\DatabaseDriverException;
use App\Http\Controllers\Controller;
use App\Http\Presenters\ObjectPresenter;
use App\Http\Presenters\QueryPresenter;
use App\Http\Requests\Objects\MaintenanceRequest;
use App\Http\Requests\Objects\ObjectActionRequest;
use App\Http\Requests\Objects\ObjectLocationRequest;
use App\Http\Requests\Objects\ObjectSaveRequest;
use App\Http\Requests\Objects\RunRoutineRequest;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Database\Objects\ObjectManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Object editor: definitions, save previews, saves, object actions, table maintenance
 * and routine runs. Logic lives in ObjectManagementService. Reading needs the "use"
 * policy; changes need schema.modify; running a routine needs sql.execute, and so do
 * saving and refreshing a materialized view (both run its query).
 */
class ObjectController extends Controller
{
    public function __construct(
        private readonly ObjectManagementService $objects,
        private readonly ObjectPresenter $presenter,
        private readonly QueryPresenter $queries,
    ) {}

    /**
     * @throws DatabaseDriverException
     */
    public function show(ObjectLocationRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->user($request, $connection);

        return response()->json(['data' => $this->presenter->read($this->objects->read($user, $connection, $request->location()))]);
    }

    /**
     * @throws DatabaseDriverException
     */
    public function preview(ObjectSaveRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->editor($request, $connection, $request->kind() === DatabaseObjectType::MaterializedView);
        $plan = $this->objects->preview($user, $connection, $request->location(), $request->statement(), $request->baseVersion());

        return response()->json(['data' => $this->presenter->savePlan($plan)]);
    }

    /**
     * @throws DatabaseDriverException
     */
    public function apply(ObjectSaveRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->editor($request, $connection, $request->kind() === DatabaseObjectType::MaterializedView);
        $saved = $this->objects->apply($user, $connection, $request->location(), $request->statement(), $request->baseVersion(), $request->planHash());

        if (! $saved['result']->succeeded) {
            return response()->json(['error' => $this->presenter->saveFailure($saved['result'])], 422);
        }

        return response()->json(['data' => $this->presenter->saved($saved)]);
    }

    /**
     * @throws DatabaseDriverException
     */
    public function action(ObjectActionRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->editor($request, $connection, $request->action() === ObjectAction::Refresh);
        $object = $request->location();
        $outcome = $this->objects->action($user, $connection, $object, $request->action(), $request->newName(), $request->confirmName(), $request->dryRun());

        if (! $outcome instanceof SchemaApplyResult) {
            return response()->json(['data' => $this->presenter->plan($outcome)]);
        }

        if (! $outcome->succeeded) {
            return response()->json(['error' => $this->presenter->failure($outcome)], 422);
        }

        $after = match ($request->action()) {
            ObjectAction::Drop => null,
            ObjectAction::Rename => $object->withName((string) $request->newName()),
            default => $object,
        };

        return response()->json(['data' => $this->presenter->applied($outcome, $after)]);
    }

    /**
     * @throws DatabaseDriverException
     */
    public function maintenance(MaintenanceRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->editor($request, $connection, false);
        $outcome = $this->objects->maintenance($user, $connection, $request->table(), $request->action(), $request->dryRun());

        return response()->json(['data' => is_array($outcome) ? ['messages' => $outcome] : $this->presenter->plan($outcome)]);
    }

    /**
     * @throws DatabaseDriverException
     */
    public function run(RunRoutineRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->user($request, $connection);
        Gate::authorize(Permission::ExecuteSql->value, $connection);
        $routine = $request->location();

        return response()->json(['data' => $this->queries->run($this->objects->run($user, $connection, new ObjectReference(
            $routine->database,
            $routine->schema,
            $routine->kind,
            $routine->name,
            null,
            $routine->lookupName,
        ), $request->arguments()))]);
    }

    private function user(Request $request, ConnectionProfile $connection): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        Gate::authorize('use', $connection);

        return $user;
    }

    private function editor(Request $request, ConnectionProfile $connection, bool $runsSql): User
    {
        $user = $this->user($request, $connection);
        Gate::authorize(Permission::ModifySchema->value, $connection);

        if ($runsSql) {
            Gate::authorize(Permission::ExecuteSql->value, $connection);
        }

        return $user;
    }
}
