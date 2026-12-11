<?php

declare(strict_types=1);

namespace App\Services\Database\Schema;

use App\Data\Database\Schema\ColumnDefinition;
use App\Data\Database\Schema\ForeignKeyDefinition;
use App\Data\Database\Schema\IndexDefinition;
use App\Data\Database\Schema\TableDefinition;
use App\Data\Database\Schema\TableOptions;

/**
 * What a table designer save changes, engine-agnostic (TableDiff's result). Each
 * driver's generator turns it into DDL.
 *
 * Column names: `from` sides and dropped objects use the live names; `to` sides,
 * added objects and `finalOrder` the desired ones. `columnRenames` maps live → desired.
 */
final readonly class TableChanges
{
    /**
     * @param  list<ColumnDefinition>  $addedColumns
     * @param  list<ColumnDefinition>  $droppedColumns
     * @param  list<array{from: ColumnDefinition, to: ColumnDefinition}>  $changedColumns
     * @param  array<string, string>  $columnRenames
     * @param  list<string>  $finalOrder
     * @param  array{from: list<string>, to: list<string>}|null  $primaryKey
     * @param  list<IndexDefinition>  $addedIndexes
     * @param  list<IndexDefinition>  $droppedIndexes
     * @param  list<array{from: IndexDefinition, to: IndexDefinition}>  $renamedIndexes
     * @param  list<ForeignKeyDefinition>  $addedForeignKeys
     * @param  list<ForeignKeyDefinition>  $droppedForeignKeys
     * @param  array{from: TableOptions, to: TableOptions}|null  $options
     */
    public function __construct(
        public ?TableDefinition $current,
        public TableDefinition $desired,
        public bool $create,
        public ?string $renameTableTo,
        public array $addedColumns,
        public array $droppedColumns,
        public array $changedColumns,
        public array $columnRenames,
        public bool $orderChanged,
        public array $finalOrder,
        public ?array $primaryKey,
        public array $addedIndexes,
        public array $droppedIndexes,
        public array $renamedIndexes,
        public array $addedForeignKeys,
        public array $droppedForeignKeys,
        public ?array $options,
    ) {}

    public function isEmpty(): bool
    {
        return ! $this->create
            && $this->renameTableTo === null
            && $this->addedColumns === []
            && $this->droppedColumns === []
            && $this->changedColumns === []
            && ! $this->orderChanged
            && $this->primaryKey === null
            && $this->addedIndexes === []
            && $this->droppedIndexes === []
            && $this->renamedIndexes === []
            && $this->addedForeignKeys === []
            && $this->droppedForeignKeys === []
            && $this->options === null;
    }

    /**
     * The desired name of a live column (unchanged when not renamed).
     */
    public function newName(string $liveName): string
    {
        return $this->columnRenames[$liveName] ?? $liveName;
    }

    public function isDropped(string $liveName): bool
    {
        foreach ($this->droppedColumns as $column) {
            if ($column->name === $liveName) {
                return true;
            }
        }

        return false;
    }
}
