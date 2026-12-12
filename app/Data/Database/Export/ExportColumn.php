<?php

declare(strict_types=1);

namespace App\Data\Database\Export;

final readonly class ExportColumn
{
    /**
     * @param  bool  $binary  The engine's type holds bytes.
     * @param  bool  $numeric  The engine's type is a number, even when its values arrive as text.
     */
    public function __construct(
        public string $name,
        public ?string $nativeType = null,
        public bool $binary = false,
        public bool $numeric = false,
    ) {}
}
