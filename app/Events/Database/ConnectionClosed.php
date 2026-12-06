<?php

declare(strict_types=1);

namespace App\Events\Database;

final readonly class ConnectionClosed
{
    /**
     * @param  string  $reason  "requested", "stale", "settings_changed" or "shutdown".
     */
    public function __construct(
        public string $connectionId,
        public ?string $database,
        public string $reason,
    ) {}
}
