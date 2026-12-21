<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AuditLogRequest;
use App\Models\AuditLog;
use App\Models\ConnectionProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * The Audit Log tab (Phase 9A): read-only, newest first, 50 per page. There is no route
 * that changes an entry.
 */
class AuditLogController extends Controller
{
    private const PER_PAGE = 50;

    public function index(AuditLogRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $action = isset($filters['action']) && is_string($filters['action']) ? $filters['action'] : '';

        $page = AuditLog::query()
            ->with('user:id,name')
            ->when(isset($filters['user']), static fn ($q) => $q->where('user_id', (int) $filters['user']))
            ->when($action !== '', static fn ($q) => $q->where('action', 'like', addcslashes($action, '%_\\').'%'))
            ->when(isset($filters['connection']), static fn ($q) => $q->where('connection_profile_id', (int) $filters['connection']))
            ->when(isset($filters['from']), static fn ($q) => $q->where('occurred_at', '>=', Carbon::parse((string) $filters['from'])->startOfDay()))
            ->when(isset($filters['to']), static fn ($q) => $q->where('occurred_at', '<=', Carbon::parse((string) $filters['to'])->endOfDay()))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, page: (int) ($filters['page'] ?? 1));

        /** @var list<AuditLog> $entries */
        $entries = $page->items();
        $ids = array_values(array_unique(array_filter(array_map(static fn (AuditLog $e): ?int => $e->connection_profile_id, $entries))));
        $names = ConnectionProfile::query()->whereKey($ids)->pluck('name', 'id');

        return response()->json([
            'data' => array_map(static fn (AuditLog $entry): array => [
                'id' => $entry->id,
                'occurredAt' => $entry->occurred_at->toAtomString(),
                'user' => $entry->user === null ? null : ['id' => $entry->user->id, 'name' => $entry->user->name],
                'action' => $entry->action,
                'ip' => $entry->ip,
                'connection' => $entry->connection_profile_id === null ? null : ['id' => $entry->connection_profile_id, 'name' => $names[$entry->connection_profile_id] ?? null],
                'subject' => $entry->subject_type === null ? null : ['type' => $entry->subject_type, 'id' => $entry->subject_id],
                'context' => (object) $entry->context,
            ], $entries),
            'meta' => ['page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }
}
