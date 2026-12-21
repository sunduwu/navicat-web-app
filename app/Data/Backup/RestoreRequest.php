<?php

declare(strict_types=1);

namespace App\Data\Backup;

use App\Enums\Backup\RestoreMode;
use App\Models\ConnectionProfile;

/**
 * Where a user asked to restore a backup.
 */
final readonly class RestoreRequest
{
    public function __construct(
        public ConnectionProfile $target,
        public RestoreMode $mode,
        public string $database,
        public ?string $confirmation,
        public bool $keepOwners,
    ) {}
}
