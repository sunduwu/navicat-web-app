<?php

declare(strict_types=1);

namespace App\Data\Database\Records;

use App\Data\Database\Metadata\TableReference;

/**
 * What the data viewer knows about a table before reading rows: its columns, the
 * columns that identify one row, and what may be edited.
 */
final readonly class TableShape
{
    /**
     * @param  list<DataColumn>  $columns
     * @param  list<string>|null  $key  Primary key, else a unique key on NOT NULL columns; null when there is none.
     */
    public function __construct(
        public TableReference $table,
        public string $kind,
        public array $columns,
        public ?array $key,
        public TableEditing $editing,
        public ?int $rowEstimate,
    ) {}

    /**
     * @return list<string>
     */
    public function columnNames(): array
    {
        return array_map(static fn (DataColumn $column): string => $column->name, $this->columns);
    }

    public function column(string $name): ?DataColumn
    {
        foreach ($this->columns as $column) {
            if ($column->name === $name) {
                return $column;
            }
        }

        return null;
    }
}
