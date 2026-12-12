<?php

declare(strict_types=1);

namespace App\Data\Export;

use App\Enums\ExportFormat;
use App\Enums\ExportSourceKind;

/**
 * A validated request for an export.
 */
final readonly class NewExport
{
    /**
     * @param  array<string, mixed>  $source  As ExportSource::fromArray() reads it.
     * @param  array<string, mixed>  $options  Of the format.
     * @param  string|null  $name  What the user calls it (queries).
     */
    public function __construct(
        public ExportFormat $format,
        public ExportSourceKind $kind,
        public array $source,
        public array $options = [],
        public ?string $name = null,
    ) {}
}
