<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\Database\DatabaseDriverException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Explorer\MetadataRequest;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Database\DatabaseMetadataService;
use App\Services\Database\ExplorerCatalog;
use App\Services\Database\MetadataCache;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Read-only metadata for the database explorer (Phase 3), lazily loaded one tree level
 * per request.
 *
 * Every endpoint: ownership-scoped route binding (404 for other users' connections),
 * the "use" policy (structure.view), and the profile must be connected for this user,
 * which is checked BEFORE the cache so a disconnected user is never served cached
 * metadata. Driver failures are DatabaseDriverExceptions with sanitized messages,
 * rendered as {"error": {code, message}} by bootstrap/app.php.
 */
class ExplorerController extends Controller
{
    public function __construct(
        private readonly DatabaseMetadataService $metadata,
        private readonly ExplorerCatalog $catalog,
        private readonly MetadataCache $cache,
    ) {}

    /**
     * @throws DatabaseDriverException
     */
    public function databases(MetadataRequest $request, ConnectionProfile $connection): JsonResponse
    {
        return $this->respond($request, $connection, fn (User $user): array => $this->catalog->databases($user, $connection, $request->refresh()));
    }

    /**
     * @throws DatabaseDriverException
     */
    public function schemas(MetadataRequest $request, ConnectionProfile $connection): JsonResponse
    {
        return $this->respond($request, $connection, fn (User $user): array => $this->catalog->schemas(
            $user, $connection, $request->database(), $request->refresh(),
        ));
    }

    /**
     * Tables, views and materialized views of a database (and schema).
     *
     * @throws DatabaseDriverException
     */
    public function objects(MetadataRequest $request, ConnectionProfile $connection): JsonResponse
    {
        return $this->respond($request, $connection, fn (User $user): array => $this->catalog->objects(
            $user, $connection, $request->database(), $request->schema(), $request->refresh(),
        ));
    }

    /**
     * Stored procedures and functions of a database (and schema).
     *
     * @throws DatabaseDriverException
     */
    public function routines(MetadataRequest $request, ConnectionProfile $connection): JsonResponse
    {
        return $this->respond($request, $connection, fn (User $user): array => $this->catalog->routines(
            $user, $connection, $request->database(), $request->schema(), $request->refresh(),
        ));
    }

    /**
     * @throws DatabaseDriverException
     */
    public function triggers(MetadataRequest $request, ConnectionProfile $connection): JsonResponse
    {
        return $this->respond($request, $connection, fn (User $user): array => $this->catalog->triggers(
            $user, $connection, $request->database(), $request->schema(), $request->refresh(),
        ));
    }

    /**
     * Columns, indexes and outgoing foreign keys of one table or view.
     *
     * @throws DatabaseDriverException
     */
    public function structure(MetadataRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $table = $request->table();

        return $this->respond($request, $connection, fn (User $user): ?array => $this->catalog->structure(
            $user, $connection, $table, $request->refresh(),
        ), sprintf('"%s" does not exist or you cannot read its columns.', $table->displayName()));
    }

    /**
     * CREATE statement of a procedure, function or trigger.
     *
     * @throws DatabaseDriverException
     */
    public function definition(MetadataRequest $request, ConnectionProfile $connection): JsonResponse
    {
        return $this->respond($request, $connection, fn (User $user): ?array => $this->catalog->definition(
            $user,
            $connection,
            $request->database(),
            $request->schema(),
            $request->objectType(),
            $request->objectName(),
            $request->tableName(),
            $request->refresh(),
        ), sprintf('"%s" does not exist or you cannot see it.', $request->objectName()));
    }

    /**
     * Objects of one database whose name contains `q`, across its schemas.
     *
     * @throws DatabaseDriverException
     */
    public function search(MetadataRequest $request, ConnectionProfile $connection): JsonResponse
    {
        return $this->respond($request, $connection, fn (User $user): array => $this->catalog->search(
            $user, $connection, $request->database(), $request->searchQuery(),
        ));
    }

    /**
     * Invalidate the cached metadata of this connection for the current user (explorer
     * "Refresh"), so every level below the refreshed node is read again.
     */
    public function refresh(Request $request, ConnectionProfile $connection): JsonResponse
    {
        Gate::authorize('use', $connection);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $this->cache->flush($user->id, $connection->id);

        return response()->json(null, 204);
    }

    /**
     * @param  Closure(User): (array<mixed>|null)  $resolve  Null means "not found".
     *
     * @throws DatabaseDriverException
     */
    private function respond(MetadataRequest $request, ConnectionProfile $connection, Closure $resolve, string $notFound = ''): JsonResponse
    {
        Gate::authorize('use', $connection);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        // Before the cache: a disconnected (or idle-expired) session gets 409, not data.
        $this->metadata->ensureConnected($user, $connection);

        $data = $resolve($user);

        if ($data === null) {
            return response()->json(['error' => ['code' => 'object_not_found', 'message' => $notFound]], 404);
        }

        return response()->json(['data' => $data]);
    }
}
