<?php

declare(strict_types=1);

namespace App\Data\Database\Metadata;

final readonly class IndexInfo
{
    /**
     * @param  list<string>  $columns  Column names or expressions, in index order.
     * @param  string|null  $method  Access method, e.g. BTREE, HASH, GIN, CLUSTERED.
     * @param  string|null  $predicate  WHERE clause of a partial/filtered index.
     * @param  list<string>  $included  Non-key columns stored in the index (SQL Server INCLUDE).
     */
    public function __construct(
        public string $name,
        public array $columns,
        public bool $unique = false,
        public bool $primary = false,
        public ?string $method = null,
        public ?string $predicate = null,
        public array $included = [],
    ) {}
}
