<?php

declare(strict_types=1);

namespace App\Data\Database\Export;

/**
 * The rows of one export source, read as they are iterated (once).
 */
final readonly class ExportRowStream
{
    /**
     * @param  list<ExportColumn>  $columns
     * @param  iterable<int, list<bool|int|float|string|RawBytes|null>>  $rows
     */
    public function __construct(
        public array $columns,
        public iterable $rows,
    ) {}
}
