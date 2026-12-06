<?php

declare(strict_types=1);

namespace App\Data\Database;

/**
 * Server-side ceilings for user connections (config/database-connections.php).
 */
final readonly class ConnectionLimits
{
    public function __construct(
        public int $connectTimeoutDefault = 10,
        public int $connectTimeoutMax = 60,
        public int $queryTimeoutDefault = 30,
        public int $queryTimeoutMax = 600,
        public int $defaultMaxRows = 1000,
        public int $hardMaxRows = 50000,
        public int $pingAfterIdleSeconds = 30,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        $int = static function (mixed $value, int $default): int {
            return is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
        };

        /** @var array<string, mixed> $timeouts */
        $timeouts = is_array($config['timeouts'] ?? null) ? $config['timeouts'] : [];
        /** @var array<string, mixed> $results */
        $results = is_array($config['results'] ?? null) ? $config['results'] : [];

        return new self(
            connectTimeoutDefault: $int($timeouts['connect_default'] ?? null, 10),
            connectTimeoutMax: $int($timeouts['connect_max'] ?? null, 60),
            queryTimeoutDefault: $int($timeouts['query_default'] ?? null, 30),
            queryTimeoutMax: $int($timeouts['query_max'] ?? null, 600),
            defaultMaxRows: $int($results['default_max_rows'] ?? null, 1000),
            hardMaxRows: $int($results['hard_max_rows'] ?? null, 50000),
            pingAfterIdleSeconds: $int($config['ping_after_idle_seconds'] ?? null, 30),
        );
    }
}
