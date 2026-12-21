<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\Permission;
use App\Exceptions\Backup\BackupRejectedException;
use App\Http\Controllers\Controller;
use App\Http\Presenters\BackupPresenter;
use App\Http\Requests\Backup\StartBackupRequest;
use App\Models\ConnectionProfile;
use App\Models\DatabaseBackup;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Backup\BackupAccess;
use App\Services\Backup\BackupService;
use App\Services\Backup\BackupStorage;
use App\Services\Export\ExportWorkerMonitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Phase 9B: backups kept on the server. Files only ever leave through "download".
 */
class BackupController extends Controller
{
    private const LISTED = 100;

    public function __construct(
        private readonly BackupService $backups,
        private readonly BackupAccess $access,
        private readonly BackupStorage $storage,
        private readonly BackupPresenter $presenter,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request, ExportWorkerMonitor $worker): JsonResponse
    {
        $user = self::user($request);
        $filters = $request->validate([
            'connection' => ['nullable', 'integer'],
            'database' => ['nullable', 'string', 'max:255'],
        ]);

        $owned = ConnectionProfile::query()->where('user_id', $user->id)->pluck('id');
        $backups = DatabaseBackup::query()
            ->with(['connectionProfile', 'creator'])
            ->where(static fn ($query) => $query->whereIn('connection_profile_id', $owned)->orWhere('created_by', $user->id))
            ->when(isset($filters['connection']), static fn ($query) => $query->where('connection_profile_id', (int) $filters['connection']))
            ->when(isset($filters['database']), static fn ($query) => $query->where('database', (string) $filters['database']))
            ->latest()->orderByDesc('id')
            ->limit(3 * self::LISTED)
            ->get()
            ->filter(fn (DatabaseBackup $backup): bool => $this->access->canSee($user, $backup) || $backup->created_by === $user->id)
            ->take(self::LISTED)
            ->map(fn (DatabaseBackup $backup): array => $this->presenter->backup($backup, $user))
            ->values();

        return response()->json(['data' => $backups, 'worker' => $worker->state()]);
    }

    public function store(StartBackupRequest $request, ConnectionProfile $connection): JsonResponse
    {
        $user = self::user($request);
        $backup = $this->backups->start($user, $connection, $request->toBackupRequest());

        return response()->json(['data' => $this->presenter->backup($backup->refresh(), $user)], 201);
    }

    public function cancel(Request $request, DatabaseBackup $backup): JsonResponse
    {
        $user = self::user($request);

        return response()->json(['data' => $this->presenter->backup($this->backups->cancel($user, $backup), $user)]);
    }

    public function destroy(Request $request, DatabaseBackup $backup): Response
    {
        $this->backups->delete(self::user($request), $backup);

        return response()->noContent();
    }

    public function download(Request $request, DatabaseBackup $backup): StreamedResponse
    {
        $user = self::user($request);
        abort_unless($this->access->canDownload($user, $backup), 403);
        if (! $this->storage->verify($backup)) {
            throw new BackupRejectedException('backup_damaged', 'This backup file is damaged or missing.', 409);
        }

        $path = $this->storage->path($backup);
        $this->audit->record('backup.downloaded', $user, BackupService::context($backup) + ['bytes' => $backup->bytes]);

        $response = response()->streamDownload(static function () use ($path): void {
            readfile($path);
        }, self::fileName($backup), [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) $backup->bytes,
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * "<database>_<yyyymmdd_hhmm>.<ext>", in the app's timezone.
     */
    private static function fileName(DatabaseBackup $backup): string
    {
        $extension = substr((string) $backup->file_path, (int) strpos((string) $backup->file_path, '.') + 1);
        $name = (string) preg_replace('/[^A-Za-z0-9_.-]+/', '_', $backup->database);
        $time = ($backup->finished_at ?? $backup->created_at)->setTimezone((string) config('app.timezone', 'UTC'));

        return trim($name, '._') !== '' ? sprintf('%s_%s.%s', $name, $time->format('Ymd_Hi'), $extension) : sprintf('backup_%s.%s', $time->format('Ymd_Hi'), $extension);
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    /** For route binding: a backup the user may see (or created). */
    public static function visible(string $id): DatabaseBackup
    {
        $user = request()->user();
        abort_unless($user instanceof User, 404);
        $backup = DatabaseBackup::query()->whereKey($id)->firstOrFail();
        abort_unless(app(BackupAccess::class)->canSee($user, $backup) || ($backup->created_by === $user->id && $user->hasPermission(Permission::BackupDatabases)), 404);

        return $backup;
    }
}
