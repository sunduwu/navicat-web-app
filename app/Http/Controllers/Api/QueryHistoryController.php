<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Presenters\QueryPresenter;
use App\Models\QueryHistoryEntry;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The signed-in user's own query history. Entries of other users are never reachable
 * (route binding is scoped to the owner).
 */
class QueryHistoryController extends Controller
{
    private const PER_PAGE = 50;

    public function __construct(private readonly QueryPresenter $presenter) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $validated = $request->validate([
            'connection' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = QueryHistoryEntry::query()->ownedBy($user)->orderByDesc('id');

        if (isset($validated['connection'])) {
            $query->where('connection_profile_id', (int) $validated['connection']);
        }

        if (is_string($validated['search'] ?? null) && trim($validated['search']) !== '') {
            $query->where('sql', 'like', '%'.addcslashes(trim($validated['search']), '%_\\').'%');
        }

        $page = $query->paginate(self::PER_PAGE);

        return response()->json([
            'data' => array_map(fn (QueryHistoryEntry $entry): array => $this->presenter->historyEntry($entry), $page->items()),
            'meta' => ['page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, QueryHistoryEntry $historyEntry): JsonResponse
    {
        $this->user($request);

        return response()->json(['data' => $this->presenter->historyEntry($historyEntry, withSql: true)]);
    }

    public function destroy(Request $request, QueryHistoryEntry $historyEntry): Response
    {
        $this->user($request);
        $historyEntry->delete();

        return response()->noContent();
    }

    public function clear(Request $request): Response
    {
        $user = $this->user($request);
        $connection = $request->validate(['connection' => ['nullable', 'integer']])['connection'] ?? null;

        QueryHistoryEntry::query()->ownedBy($user)
            ->when($connection !== null, fn ($query) => $query->where('connection_profile_id', (int) $connection))
            ->delete();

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
