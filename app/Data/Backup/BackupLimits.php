<?php

declare(strict_types=1);

namespace App\Data\Backup;

/**
 * Limits of backups and restores (config/backups.php).
 */
final readonly class BackupLimits
{
    public function __construct(
        public int $minFreeBytes = 2147483648,
        public int $maxTotalBytes = 21474836480,
        public int $timeoutSeconds = 7200,
        public int $safetyDays = 7,
        public int $maxPending = 3,
        // How often progress is saved and cancel is looked for (seconds).
        public float $progressSeconds = 2.0,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        $int = static fn (string $key, int $default): int => is_numeric($config[$key] ?? null) && (int) $config[$key] > 0 ? (int) $config[$key] : $default;

        return new self(
            minFreeBytes: $int('min_free_mb', 2048) * 1024 * 1024,
            maxTotalBytes: $int('max_total_gb', 20) * 1024 * 1024 * 1024,
            timeoutSeconds: $int('timeout_seconds', 7200),
            safetyDays: $int('safety_days', 7),
            maxPending: $int('max_pending', 3),
        );
    }
}
