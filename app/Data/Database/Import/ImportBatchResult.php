<?php

declare(strict_types=1);

namespace App\Data\Database\Import;

final readonly class ImportBatchResult
{
    /**
     * @param  int  $updated  Existing rows that took the values of the file.
     * @param  int  $kept  Rows of the file left out because the table had them.
     */
    public function __construct(
        public int $inserted,
        public int $updated,
        public int $kept,
    ) {}
}
