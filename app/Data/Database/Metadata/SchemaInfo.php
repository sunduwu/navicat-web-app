<?php

declare(strict_types=1);

namespace App\Data\Database\Metadata;

final readonly class SchemaInfo
{
    public function __construct(
        public string $name,
        public bool $isSystem = false,
        public ?string $owner = null,
    ) {}
}
