<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Contracts\System\ExtensionInspector;
use App\Enums\Backup\BackupStatus;
use App\Enums\Backup\RestoreStatus;
use App\Enums\ExportStatus;
use App\Enums\ImportStatus;
use App\Models\DatabaseBackup;
use App\Models\DatabaseRestore;
use App\Models\DataExport;
use App\Models\DataImport;
use Illuminate\Contracts\Cache\Repository;

/**
 * Whether a queue worker for exports and imports is there, and what its PHP can do. Workers say so
 * in the shared cache; the web process only reads it.
 */
final readonly class ExportWorkerMonitor
{
    public const QUEUE_CONNECTION = 'exports';

    /** A running export that was silent for this long may have lost its worker. */
    public const SILENT_SECONDS = 120;

    private const ONLINE_SECONDS = 20;

    private const CACHE_KEY = 'exports:worker';

    private const EXTENSIONS = ['pdo_mysql', 'pdo_pgsql', 'pdo_sqlite', 'zip'];

    public function __construct(private Repository $cache, private ExtensionInspector $extensions) {}

    public function beat(): void
    {
        $this->cache->put(self::CACHE_KEY, [
            'at' => now()->getTimestamp(),
            'extensions' => array_values(array_filter(self::EXTENSIONS, $this->extensions->isLoaded(...))),
        ], 86400);
    }

    /**
     * @return array{status: 'online'|'busy'|'offline', extensions: list<string>} The
     *                                                                            extensions of the worker last seen.
     */
    public function state(): array
    {
        /** @var array{at: int, extensions: list<string>}|null $last */
        $last = $this->cache->get(self::CACHE_KEY);

        return [
            'status' => match (true) {
                $last !== null && now()->getTimestamp() - $last['at'] <= self::ONLINE_SECONDS => 'online',
                // It does not look for jobs while it works on one.
                DataExport::query()->where('status', ExportStatus::Running)->where('heartbeat_at', '>', now()->subSeconds(self::SILENT_SECONDS))->exists(),
                DataImport::query()->whereIn('status', [ImportStatus::Running, ImportStatus::Inspecting])->where('heartbeat_at', '>', now()->subSeconds(self::SILENT_SECONDS))->exists(),
                // Phase 9B: backups and restores run in the same worker.
                DatabaseBackup::query()->where('status', BackupStatus::Running->value)->where('heartbeat_at', '>', now()->subSeconds(self::SILENT_SECONDS))->exists(),
                DatabaseRestore::query()->where('status', RestoreStatus::Running->value)->where('heartbeat_at', '>', now()->subSeconds(self::SILENT_SECONDS))->exists() => 'busy',
                default => 'offline',
            },
            'extensions' => $last['extensions'] ?? [],
        ];
    }
}
