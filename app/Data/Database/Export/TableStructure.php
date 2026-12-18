<?php

declare(strict_types=1);

namespace App\Data\Database\Export;

/**
 * How an SQL export recreates one table. Each list runs for every table before the next
 * list begins, so that tables can reference each other in any order.
 */
final readonly class TableStructure
{
    /**
     * @param  string  $target  The table's quoted name in the file.
     * @param  list<string>  $insertColumns  Columns a value can be written to (not generated ones).
     * @param  bool  $overridingSystemValue  INSERTs must override a GENERATED ALWAYS identity.
     * @param  list<string>  $dropReferences  Drop what would keep the table from being dropped.
     * @param  list<string>  $drop
     * @param  list<string>  $create
     * @param  list<string>  $counters  Put automatic numbers where the source's are (belongs to the data).
     * @param  list<string>  $dataCounters  The same for rows that go into an existing table.
     * @param  list<string>  $indexes  Keys and indexes that are faster to build after the data.
     * @param  list<string>  $references  Foreign keys.
     * @param  list<string>  $omitted  What is left out, in words for the user.
     * @param  array{column: string, on: string, off: string}|null  $identityInsert  SQL Server: the identity
     *                                                                               column, and the statements that let rows give it values.
     */
    public function __construct(
        public string $target,
        public array $insertColumns,
        public bool $overridingSystemValue = false,
        public array $dropReferences = [],
        public array $drop = [],
        public array $create = [],
        public array $counters = [],
        public array $dataCounters = [],
        public array $indexes = [],
        public array $references = [],
        public array $omitted = [],
        public ?array $identityInsert = null,
    ) {}
}
