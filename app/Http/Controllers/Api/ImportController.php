<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\ImportFormat;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Presenters\ImportPresenter;
use App\Http\Requests\Imports\CreateImportRequest;
use App\Http\Requests\Imports\InspectImportRequest;
use App\Http\Requests\Imports\StartImportRequest;
use App\Models\ConnectionProfile;
use App\Models\DataImport;
use App\Models\User;
use App\Services\Export\ExportWorkerMonitor;
use App\Services\Import\ImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Imports of the signed-in user. Another user's import is not found (route binding).
 */
class ImportController extends Controller
{
    public function __construct(
        private readonly ImportService $imports,
        private readonly ImportPresenter $presenter,
    ) {}

    public function index(Request $request, ExportWorkerMonitor $worker): JsonResponse
    {
        $imports = $this->imports->recent($this->user($request));

        return response()->json([
            'data' => array_map($this->presenter->import(...), $imports),
            'worker' => $worker->state(),
        ]);
    }

    public function store(CreateImportRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->user($request);
        Gate::authorize('use', $connection);
        $format = $request->importFormat();
        $target = $request->target();
        $this->authorizeWrite($connection, $format, $format !== ImportFormat::Sql && $target['table'] === null);

        return response()->json(['data' => $this->presenter->import($this->imports->create($user, $connection, $request->string('name')->toString(), $request->integer('size'), $format, $target))], 201);
    }

    public function show(Request $request, DataImport $import): JsonResponse
    {
        $this->user($request);

        return response()->json(['data' => $this->presenter->detail($import)]);
    }

    public function append(Request $request, DataImport $import): JsonResponse
    {
        $this->user($request);
        $offset = $request->query('offset');
        abort_unless(is_string($offset) && ctype_digit($offset), 422);

        return response()->json(['data' => $this->presenter->import($this->imports->append($import, (int) $offset, $request->getContent()))]);
    }

    public function inspect(InspectImportRequest $request, DataImport $import): JsonResponse
    {
        $this->user($request);
        $this->authorizeConnection($import);

        return response()->json(['data' => $this->presenter->import($this->imports->inspect($import, $request->options()))]);
    }

    public function start(StartImportRequest $request, DataImport $import): JsonResponse
    {
        $this->user($request);
        $profile = $this->authorizeConnection($import);
        $plan = $request->plan();
        $this->authorizeWrite($profile, $import->format, $plan->newTable !== null);

        return response()->json(['data' => $this->presenter->import($this->imports->start($import, $plan, $request->boolean('acceptNoRollback')))]);
    }

    public function cancel(Request $request, DataImport $import): JsonResponse
    {
        return response()->json(['data' => $this->presenter->import($this->imports->cancel($this->user($request), $import))]);
    }

    public function destroy(Request $request, DataImport $import): Response
    {
        $this->imports->delete($this->user($request), $import);

        return response()->noContent();
    }

    public function rejected(Request $request, DataImport $import): BinaryFileResponse
    {
        $this->user($request);
        $path = $this->imports->rejected($import);
        $base = Str::contains($import->name, '.') ? Str::beforeLast($import->name, '.') : $import->name;
        // A name sent straight to the API may hold what a download name cannot.
        $base = (string) preg_replace('/[\/\\\\%\x00-\x1F\x7F]/', '_', $base);
        $response = response()->download($path, $base.'-rejected.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        Gate::authorize(Permission::ImportData->value);

        return $user;
    }

    private function authorizeConnection(DataImport $import): ConnectionProfile
    {
        $profile = $import->connectionProfile;
        abort_if($profile === null, 409, 'The connection of this import was deleted.');
        Gate::authorize('use', $profile);
        Gate::authorize(Permission::ImportData->value, $profile);

        return $profile;
    }

    /**
     * Rows need records.modify, a new table schema.modify; an SQL file may do anything,
     * so it needs sql.execute and schema.modify. All on the target connection (its share).
     */
    private function authorizeWrite(ConnectionProfile $connection, ImportFormat $format, bool $newTable): void
    {
        Gate::authorize(Permission::ImportData->value, $connection);

        if ($format === ImportFormat::Sql) {
            Gate::authorize(Permission::ExecuteSql->value, $connection);
            Gate::authorize(Permission::ModifySchema->value, $connection);

            return;
        }

        Gate::authorize(Permission::ModifyRecords->value, $connection);

        if ($newTable) {
            Gate::authorize(Permission::ModifySchema->value, $connection);
        }
    }
}
