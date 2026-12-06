<?php

declare(strict_types=1);

namespace App\Data\Database\Metadata;

final readonly class ForeignKeyInfo
{
    /**
     * @param  list<string>  $columns
     * @param  list<string>  $referencedColumns  Same order as $columns.
     * @param  string|null  $onUpdate  Referential action as reported by the engine, e.g. "CASCADE", "NO ACTION".
     */
    public function __construct(
        public string $name,
        public array $columns,
        public TableReference $referencedTable,
        public array $referencedColumns,
        public ?string $onUpdate = null,
        public ?string $onDelete = null,
    ) {}
}
