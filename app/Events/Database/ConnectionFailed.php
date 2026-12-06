<?php

declare(strict_types=1);

namespace App\Events\Database;

use App\Enums\DatabaseType;

final readonly class ConnectionFailed
{
    /**
     * @param  string  $errorCode  DatabaseDriverException::errorCode(), e.g. "authentication_failed".
     */
    public function __construct(
        public string $connectionId,
        public DatabaseType $type,
        public ?string $database,
        public string $errorCode,
    ) {}
}
