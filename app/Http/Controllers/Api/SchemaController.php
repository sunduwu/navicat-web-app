<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Schema\SchemaApplyResult;
use App\Enums\Permission;
use App\Enums\TableAction;
use App\Exceptions\Database\DatabaseDriverException;
use App\Http\Controllers\Controller;
use App\Http\Presenters\SchemaPresenter;
use App\Http\Requests\Schema\TableActionRequest;
use App\Http\Requests\Schema\TableDefinitionRequest;
use App\Http\Requests\Schema\TableLocationRequest;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Database\SchemaManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Table designer: the editable definition, previews, applied changes and table actions.
 * Logic lives in SchemaManagementService. Reading needs the "use" policy
 * (structure.view); everything that changes the schema also needs schema.modify.
 */
class SchemaController extends Controller
{
    public function __construct(
        private readonly SchemaManagementService $schema,
        private readonly SchemaPresenter $presenter,
    ) {}

    /**
     * @throws DatabaseDriverException
     */
    public function table(TableLocationRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->user($request, $connection);

        if (! $request->hasTable()) {
            return response()->json(['data' => $this->presenter->editorInfo($this->schema->editorInfo($user, $connection, $request->database()))]);
        }

        return response()->json(['data' => $this->presenter->definition($this->schema->definition($user, $connection, $request->table()))]);
    }

    /**
     * @throws DatabaseDriverException
     */
    public function preview(TableDefinitionRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->editor($request, $connection);
        $plan = $this->schema->preview($user, $connection, $request->existing(), $request->target(), $request->definition(), $request->baseVersion());

        return response()->json(['data' => $this->presenter->plan($plan)]);
    }

    /**
     * @throws DatabaseDriverException
     */
    public function apply(TableDefinitionRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->editor($request, $connection);
        $result = $this->schema->apply($user, $connection, $request->existing(), $request->target(), $request->definition(), $request->baseVersion(), $request->planHash());

        if (! $result->succeeded) {
            return response()->json(['error' => $this->presenter->failure($result)], 422);
        }

        return response()->json(['data' => $this->presenter->applied($result, $this->schema->find($user, $connection, $request->target()))]);
    }

    /**
     * @throws DatabaseDriverException
     */
    public function action(TableActionRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->editor($request, $connection);
        $outcome = $this->schema->action(
            $user,
            $connection,
            $request->table(),
            $request->action(),
            $request->newName(),
            $request->cascade(),
            $request->confirmName(),
            $request->dryRun(),
        );

        if (! $outcome instanceof SchemaApplyResult) {
            return response()->json(['data' => $this->presenter->plan($outcome)]);
        }

        if (! $outcome->succeeded) {
            return response()->json(['error' => $this->presenter->failure($outcome)], 422);
        }

        $table = $request->table();
        $definition = match ($request->action()) {
            TableAction::Drop => null,
            TableAction::Rename => $this->schema->find($user, $connection, new TableReference((string) $request->newName(), $table->schema, $table->database)),
            TableAction::Truncate => $this->schema->find($user, $connection, $table),
        };

        return response()->json(['data' => $this->presenter->applied($outcome, $definition)]);
    }

    private function user(Request $request, ConnectionProfile $connection): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        Gate::authorize('use', $connection);

        return $user;
    }

    private function editor(Request $request, ConnectionProfile $connection): User
    {
        $user = $this->user($request, $connection);
        Gate::authorize(Permission::ModifySchema->value, $connection);

        return $user;
    }
}
