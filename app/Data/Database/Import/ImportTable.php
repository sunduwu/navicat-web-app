<?php

declare(strict_types=1);

namespace App\Data\Database\Import;

use App\Data\Database\Metadata\TableReference;

/**
 * The table an import writes to, as the import sees it.
 */
final readonly class ImportTable
{
    /**
     * @param  list<ImportColumn>  $columns  In the table's order.
     * @param  list<list<string>>  $keys  Columns of the primary key first, then of each plain
     *                                    unique key (no partial or expression indexes).
     * @param  bool  $transactional  Whether rows written can be rolled back.
     */
    public function __construct(
        public TableReference $table,
        public array $columns,
        public array $keys,
        public bool $transactional,
    ) {}

    /**
     * Changes when anything above changes, to tell a mapping made for another table.
     */
    public function version(): string
    {
        return hash('sha256', (string) json_encode([
            $this->table->database, $this->table->schema, $this->table->name,
            array_map(static fn (ImportColumn $column): array => [
                $column->name, $column->dataType, $column->kind->value, $column->scale, $column->nullable, $column->hasDefault, $column->generated,
                $column->collation, $column->codePage,
            ], $this->columns),
            $this->keys,
            $this->transactional,
        ]));
    }

    public function column(string $name): ?ImportColumn
    {
        foreach ($this->columns as $column) {
            if ($column->name === $name) {
                return $column;
            }
        }

        return null;
    }
}
