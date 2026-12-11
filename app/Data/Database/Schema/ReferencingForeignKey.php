<?php

declare(strict_types=1);

namespace App\Data\Database\Schema;

use App\Data\Database\Metadata\TableReference;

/**
 * A foreign key on another table that references the table being changed.
 */
final readonly class ReferencingForeignKey
{
    /**
     * @param  list<string>  $referencedColumns  Columns of the referenced (our) table.
     */
    public function __construct(
        public string $name,
        public TableReference $source,
        public array $referencedColumns = [],
    ) {}

    public function displayName(): string
    {
        return implode('.', array_filter([$this->source->schema, $this->source->name, $this->name], static fn (?string $part): bool => $part !== null && $part !== ''));
    }
}
