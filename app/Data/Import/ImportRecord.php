<?php

declare(strict_types=1);

namespace App\Data\Import;

use App\Data\Database\Export\RawBytes;

/**
 * One record of a file. Numbers are text as written; a field that the record does not
 * have is not in `values`. A record with an error is a bad row, whatever it holds.
 */
final readonly class ImportRecord
{
    /**
     * @param  int  $position  Line, row or record number (ImportFormat::positionName()).
     * @param  array<array-key, string|bool|RawBytes|null>  $values  By field name (PHP turns names like "2024" into integer keys).
     */
    public function __construct(
        public int $position,
        public array $values,
        public ?string $error = null,
    ) {}
}
