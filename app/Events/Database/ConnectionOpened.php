<?php

declare(strict_types=1);

namespace App\Events\Database;

use App\Enums\DatabaseType;

/**
 * A user connection was opened. Carries no credentials; consumed by audit logging (Phase 9).
 */
final readonly class ConnectionOpened
{
    public function __construct(
        public string $connectionId,
        public DatabaseType $type,
        public ?string $database,
        public ?string $host,
        public bool $reconnected = false,
    ) {}
}
