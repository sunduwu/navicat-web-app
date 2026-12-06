<?php

declare(strict_types=1);

namespace App\Data\Database\Query;

use InvalidArgumentException;

/**
 * Execution limits for a single statement. Build instances through
 * DatabaseConnectionManager::queryOptions() so server-side maximums are applied.
 */
final readonly class QueryOptions
{
    /**
     * @param  int  $maxRows  Drivers fetch at most this many rows (plus one to detect truncation)
     *                        and must never buffer the complete result set.
     * @param  bool  $readOnly  Drivers enforce this with an engine mechanism (read-only transaction,
     *                          session setting, PRAGMA query_only…), never by inspecting the SQL text.
     *                          If the engine cannot enforce it the driver throws UnsupportedFeatureException.
     */
    public function __construct(
        public int $maxRows = 1000,
        public int $timeoutSeconds = 30,
        public bool $readOnly = false,
    ) {
        if ($maxRows < 1) {
            throw new InvalidArgumentException('maxRows must be at least 1.');
        }

        if ($timeoutSeconds < 1) {
            throw new InvalidArgumentException('timeoutSeconds must be at least 1.');
        }
    }
}
