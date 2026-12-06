<?php

declare(strict_types=1);

namespace App\Events\Database;

use App\Enums\DatabaseType;

final readonly class ConnectionTested
{
    public function __construct(
        public string $connectionId,
        public DatabaseType $type,
        public bool $success,
        public ?string $errorCode,
    ) {}
}
