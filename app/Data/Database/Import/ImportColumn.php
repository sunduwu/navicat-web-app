<?php

declare(strict_types=1);

namespace App\Data\Database\Import;

use App\Enums\ImportValueKind;

/**
 * A column of the table an import writes to.
 */
final readonly class ImportColumn
{
    /**
     * @param  string  $dataType  The type as the engine reports it.
     * @param  int|null  $scale  Digits after the point of a decimal, or of a second; null when not limited.
     * @param  bool  $hasDefault  A default or an automatic value (auto-increment, identity).
     * @param  string|null  $collation  SQL Server: the column's collation.
     * @param  string|null  $codePage  SQL Server: the code page its text is stored in ("CP1252"), null for Unicode.
     */
    public function __construct(
        public string $name,
        public string $dataType,
        public ImportValueKind $kind,
        public ?int $scale,
        public bool $nullable,
        public bool $hasDefault,
        public bool $generated,
        public ?string $collation = null,
        public ?string $codePage = null,
    ) {}
}
