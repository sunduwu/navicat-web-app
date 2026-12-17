<?php

declare(strict_types=1);

namespace App\Data\Database\Import;

use App\Enums\DuplicateAction;

/**
 * How an import writes: into which columns, and what it does with duplicates.
 */
final readonly class ImportWrite
{
    /**
     * @param  list<string>  $columns  The columns each row has values for, in that order.
     * @param  list<string>|null  $key  Columns of a key of the table, all among $columns; needed unless duplicates are reported.
     */
    public function __construct(
        public ImportTable $table,
        public array $columns,
        public DuplicateAction $duplicates,
        public ?array $key,
        public int $timeoutSeconds,
    ) {}
}
