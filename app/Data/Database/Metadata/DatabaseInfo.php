<?php

declare(strict_types=1);

namespace App\Data\Database\Metadata;

final readonly class DatabaseInfo
{
    public function __construct(
        public string $name,
        public bool $isSystem = false,
        public ?string $charset = null,
        public ?string $collation = null,
        public ?int $sizeBytes = null,
    ) {}
}
