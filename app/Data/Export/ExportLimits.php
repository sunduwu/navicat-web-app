<?php

declare(strict_types=1);

namespace App\Data\Export;

/**
 * Limits of background exports (config/database-connections.php "exports").
 */
final readonly class ExportLimits
{
    public function __construct(
        public int $maxPending = 3,
        public int $maxTables = 200,
        public int $maxSelectedRows = 5000,
        public int $maxFileBytes = 2147483648,
        public int $minFreeBytes = 524288000,
        public int $timeoutSeconds = 3600,
        public int $retentionHours = 24,
        public int $requestsPerMinute = 20,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        $int = static fn (string $key, int $default): int => is_numeric($config[$key] ?? null) && (int) $config[$key] > 0 ? (int) $config[$key] : $default;

        return new self(
            maxPending: $int('max_pending', 3),
            maxTables: $int('max_tables', 200),
            maxSelectedRows: $int('max_selected_rows', 5000),
            maxFileBytes: $int('max_file_bytes', 2147483648),
            minFreeBytes: $int('min_free_bytes', 524288000),
            timeoutSeconds: $int('timeout_seconds', 3600),
            retentionHours: $int('retention_hours', 24),
            requestsPerMinute: $int('requests_per_minute', 20),
        );
    }
}
