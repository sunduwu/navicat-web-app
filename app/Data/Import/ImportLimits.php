<?php

declare(strict_types=1);

namespace App\Data\Import;

/**
 * Limits of imports (config/database-connections.php "imports").
 */
final readonly class ImportLimits
{
    /** Bytes of one record, or of one statement of an SQL file. */
    public const MAX_ROW_BYTES = 16777216;

    public const MAX_COLUMNS = 1000;

    /** Bad rows kept for the report. */
    public const MAX_REPORTED = 1000;

    public function __construct(
        public int $maxPending = 3,
        public int $maxFileBytes = 1073741824,
        public int $maxPieceBytes = 4194304,
        public int $minFreeBytes = 524288000,
        public int $timeoutSeconds = 3600,
        public int $retentionHours = 24,
        public int $requestsPerMinute = 20,
        public int $piecesPerMinute = 600,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        $int = static fn (string $key, int $default): int => is_numeric($config[$key] ?? null) && (int) $config[$key] > 0 ? (int) $config[$key] : $default;

        return new self(
            maxPending: $int('max_pending', 3),
            maxFileBytes: $int('max_file_bytes', 1073741824),
            maxPieceBytes: $int('max_piece_bytes', 4194304),
            minFreeBytes: $int('min_free_bytes', 524288000),
            timeoutSeconds: $int('timeout_seconds', 3600),
            retentionHours: $int('retention_hours', 24),
            requestsPerMinute: $int('requests_per_minute', 20),
            piecesPerMinute: $int('pieces_per_minute', 600),
        );
    }
}
