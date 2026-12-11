<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Data\Database\Editor\EditorLimits;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Presenters\QueryPresenter;
use App\Http\Requests\Query\SavedQueryRequest;
use App\Models\SavedQuery;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Named SQL scripts of the signed-in user (route binding is scoped to the owner).
 */
class SavedQueryController extends Controller
{
    public function __construct(
        private readonly QueryPresenter $presenter,
        private readonly EditorLimits $limits,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $queries = SavedQuery::query()->ownedBy($user)->orderBy('name')->orderBy('id')->get();

        return response()->json(['data' => $queries->map(fn (SavedQuery $query): array => $this->presenter->savedQuery($query, withSql: false))->all()]);
    }

    public function store(SavedQueryRequest $request): JsonResponse
    {
        $user = $this->user($request);

        if (SavedQuery::query()->ownedBy($user)->count() >= $this->limits->savedQueriesLimit) {
            throw ValidationException::withMessages(['name' => sprintf('You can keep at most %d saved queries.', $this->limits->savedQueriesLimit)]);
        }

        $query = new SavedQuery($request->values());
        $query->user_id = $user->id;
        $query->save();

        return response()->json(['data' => $this->presenter->savedQuery($query)], 201);
    }

    public function show(Request $request, SavedQuery $savedQuery): JsonResponse
    {
        $this->user($request);

        return response()->json(['data' => $this->presenter->savedQuery($savedQuery)]);
    }

    public function update(SavedQueryRequest $request, SavedQuery $savedQuery): JsonResponse
    {
        $this->user($request);
        $savedQuery->fill($request->values())->save();

        return response()->json(['data' => $this->presenter->savedQuery($savedQuery)]);
    }

    public function destroy(Request $request, SavedQuery $savedQuery): Response
    {
        $this->user($request);
        $savedQuery->delete();

        return response()->noContent();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        Gate::authorize(Permission::ExecuteSql->value);

        return $user;
    }
}
