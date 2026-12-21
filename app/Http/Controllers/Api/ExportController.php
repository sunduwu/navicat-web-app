<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\ExportSourceKind;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Presenters\ExportPresenter;
use App\Http\Requests\Exports\CreateExportRequest;
use App\Models\ConnectionProfile;
use App\Models\DataExport;
use App\Models\User;
use App\Services\Export\ExportService;
use App\Services\Export\ExportWorkerMonitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Background exports: start, list, cancel, download, delete. Logic lives in
 * ExportService. Everything needs data.export; {export} only resolves the user's own.
 */
class ExportController extends Controller
{
    public function __construct(
        private readonly ExportService $exports,
        private readonly ExportPresenter $presenter,
    ) {}

    public function index(Request $request, ExportWorkerMonitor $worker): JsonResponse
    {
        $exports = $this->exports->recent($this->user($request));

        return response()->json([
            'data' => array_map($this->presenter->export(...), $exports),
            'worker' => $worker->state(),
        ]);
    }

    public function store(CreateExportRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $user = $this->user($request);
        Gate::authorize('use', $connection);
        Gate::authorize(Permission::ExportData->value, $connection);
        $export = $request->newExport();

        if ($export->kind === ExportSourceKind::Query) {
            Gate::authorize(Permission::ExecuteSql->value, $connection);
        }

        return response()->json(['data' => $this->presenter->export($this->exports->create($user, $connection, $export))], 201);
    }

    public function cancel(Request $request, DataExport $export): JsonResponse
    {
        return response()->json(['data' => $this->presenter->export($this->exports->cancel($this->user($request), $export))]);
    }

    public function download(Request $request, DataExport $export): BinaryFileResponse
    {
        $user = $this->user($request);
        // A finished file still needs current access to its connection (Phase 9A).
        $profile = $export->connectionProfile;
        abort_if($profile === null || ! $user->can('use', $profile) || ! $user->can(Permission::ExportData->value, $profile), 403);
        $path = $this->exports->download($user, $export);
        $response = response()->download($path, $export->fileName(), [
            'Content-Type' => $export->mime(),
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function destroy(Request $request, DataExport $export): Response
    {
        $this->exports->delete($this->user($request), $export);

        return response()->noContent();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        Gate::authorize(Permission::ExportData->value);

        return $user;
    }
}
