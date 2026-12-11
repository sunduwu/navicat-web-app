<?php

declare(strict_types=1);

namespace App\Services\Database\Schema;

use App\Data\Database\Schema\ColumnDefinition;
use App\Data\Database\Schema\ForeignKeyDefinition;
use App\Data\Database\Schema\IndexDefinition;
use App\Data\Database\Schema\TableDefinition;
use App\Enums\DefaultKind;
use App\Exceptions\Database\SchemaChangeRejectedException;

/**
 * Compares the live table with the designer's desired definition.
 *
 * Objects are matched by `originalName`, so a rename is never mistaken for drop + add.
 * An index or foreign key whose definition changed is dropped and re-added (no engine
 * alters them in place). Locked objects may be dropped or kept as they are. Renames
 * onto a name another live column still holds (swaps, or reusing a dropped column's
 * name) are refused: engines apply renames one by one, so they would collide.
 */
final class TableDiff
{
    /**
     * @throws SchemaChangeRejectedException
     */
    public function compare(?TableDefinition $current, TableDefinition $desired): TableChanges
    {
        $this->assertReferencesExist($desired);

        if ($current === null) {
            return new TableChanges(
                current: null,
                desired: $desired,
                create: true,
                renameTableTo: null,
                addedColumns: $desired->columns,
                droppedColumns: [],
                changedColumns: [],
                columnRenames: [],
                orderChanged: false,
                finalOrder: $this->names($desired->columns),
                primaryKey: $desired->primaryKey === [] ? null : ['from' => [], 'to' => $desired->primaryKey],
                addedIndexes: $desired->indexes,
                droppedIndexes: [],
                renamedIndexes: [],
                addedForeignKeys: $desired->foreignKeys,
                droppedForeignKeys: [],
                options: null,
            );
        }

        [$added, $dropped, $changed, $renames] = $this->columns($current, $desired);
        [$addedIndexes, $droppedIndexes, $renamedIndexes] = $this->indexes($current, $desired, $renames);
        [$addedKeys, $droppedKeys] = $this->foreignKeys($current, $desired, $renames);

        $livePrimaryKey = array_map(static fn (string $name): string => $renames[$name] ?? $name, $current->primaryKey);
        $options = $current->options->toArray() === $desired->options->toArray() ? null : ['from' => $current->options, 'to' => $desired->options];

        return new TableChanges(
            current: $current,
            desired: $desired,
            create: false,
            renameTableTo: $desired->table->name !== $current->table->name ? $desired->table->name : null,
            addedColumns: $added,
            droppedColumns: $dropped,
            changedColumns: $changed,
            columnRenames: $renames,
            orderChanged: $this->orderChanged($current, $desired, $dropped),
            finalOrder: $this->names($desired->columns),
            primaryKey: $livePrimaryKey === $desired->primaryKey ? null : ['from' => $current->primaryKey, 'to' => $desired->primaryKey],
            addedIndexes: $addedIndexes,
            droppedIndexes: $droppedIndexes,
            renamedIndexes: $renamedIndexes,
            addedForeignKeys: $addedKeys,
            droppedForeignKeys: $droppedKeys,
            options: $options,
        );
    }

    /**
     * @return array{list<ColumnDefinition>, list<ColumnDefinition>, list<array{from: ColumnDefinition, to: ColumnDefinition}>, array<string, string>}
     *
     * @throws SchemaChangeRejectedException
     */
    private function columns(TableDefinition $current, TableDefinition $desired): array
    {
        $live = [];

        foreach ($current->columns as $column) {
            $live[$column->name] = $column;
        }

        $added = [];
        $changed = [];
        $renames = [];
        $kept = [];

        foreach ($desired->columns as $column) {
            if ($column->isNew()) {
                $added[] = $column;

                continue;
            }

            $from = $live[(string) $column->originalName] ?? throw $this->invalid(sprintf('Column “%s” no longer exists in the table. Reload the structure.', $column->originalName));

            if (isset($kept[$from->name])) {
                throw $this->invalid(sprintf('Column “%s” is used twice in the definition.', $from->name));
            }

            $kept[$from->name] = true;

            if ($column->default->kind === DefaultKind::Preserved && $column->default != $from->default) {
                throw $this->invalid(sprintf('Column “%s”: only the existing default can be kept as it is.', $column->name));
            }

            if ($column->generationExpression !== $from->generationExpression || ($column->locked() && ! $from->locked())) {
                throw $this->invalid(sprintf('Column “%s”: generated columns cannot be edited here.', $from->name));
            }

            $differs = $column->name !== $from->name || $column->spec() !== $from->spec();

            if ($from->locked() && $differs) {
                throw $this->invalid(sprintf('“%s” cannot be edited here: %s.', $from->name, $from->lockReason));
            }

            if ($differs) {
                $changed[] = ['from' => $from, 'to' => $column];
            }

            if ($column->name !== $from->name) {
                $renames[$from->name] = $column->name;
            }
        }

        $dropped = array_values(array_filter($current->columns, static fn (ColumnDefinition $column): bool => ! isset($kept[$column->name])));

        foreach ($renames as $from => $to) {
            foreach ($current->columns as $other) {
                if ($other->name !== $from && mb_strtolower($other->name) === mb_strtolower($to)) {
                    throw new SchemaChangeRejectedException(
                        sprintf('Column “%s” cannot be renamed to “%s” while another column still has that name. Save the renames in two steps.', $from, $to),
                        'rename_conflict',
                    );
                }
            }
        }

        return [$added, $dropped, $changed, $renames];
    }

    /**
     * @param  array<string, string>  $renames
     * @return array{list<IndexDefinition>, list<IndexDefinition>, list<array{from: IndexDefinition, to: IndexDefinition}>}
     *
     * @throws SchemaChangeRejectedException
     */
    private function indexes(TableDefinition $current, TableDefinition $desired, array $renames): array
    {
        $live = [];

        foreach ($current->indexes as $index) {
            $live[$index->name] = $index;
        }

        $added = [];
        $dropped = [];
        $renamed = [];
        $kept = [];

        foreach ($desired->indexes as $index) {
            $from = $index->originalName === null ? null : ($live[$index->originalName] ?? null);

            if ($from === null || isset($kept[$from->name])) {
                $added[] = $index;

                continue;
            }

            $kept[$from->name] = true;

            // The definition and lock come from the live index, never from the client.
            if ($index->definition !== $from->definition || $index->lockReason !== $from->lockReason) {
                throw $this->invalid(sprintf('“%s” cannot be edited here: %s.', $from->name, $from->lockReason ?? 'its definition is read from the database'));
            }

            $sameSpec = $this->renamedSpec($from->spec(), $from->columns, $renames) === $index->spec() && $from->constraint === $index->constraint;

            if ($from->locked() && (! $sameSpec || $index->name !== $from->name)) {
                throw $this->invalid(sprintf('“%s” cannot be edited here: %s.', $from->name, $from->lockReason));
            }

            if (! $sameSpec) {
                $dropped[] = $from;
                $added[] = $index;
            } elseif ($index->name !== $from->name) {
                $renamed[] = ['from' => $from, 'to' => $index];
            }
        }

        foreach ($current->indexes as $index) {
            if (! isset($kept[$index->name])) {
                $dropped[] = $index;
            }
        }

        foreach ($renamed as $pair) {
            foreach ($current->indexes as $other) {
                if ($other->name !== $pair['from']->name && mb_strtolower($other->name) === mb_strtolower($pair['to']->name)) {
                    throw new SchemaChangeRejectedException(
                        sprintf('Index “%s” cannot be renamed to “%s” while another index still has that name. Save the renames in two steps.', $pair['from']->name, $pair['to']->name),
                        'rename_conflict',
                    );
                }
            }
        }

        return [$added, $dropped, $renamed];
    }

    /**
     * @param  array<string, string>  $renames
     * @return array{list<ForeignKeyDefinition>, list<ForeignKeyDefinition>}
     */
    private function foreignKeys(TableDefinition $current, TableDefinition $desired, array $renames): array
    {
        $live = [];

        foreach ($current->foreignKeys as $key) {
            $live[$key->name] = $key;
        }

        $added = [];
        $dropped = [];
        $kept = [];

        foreach ($desired->foreignKeys as $key) {
            $from = $key->originalName === null ? null : ($live[$key->originalName] ?? null);

            if ($from === null || isset($kept[$from->name])) {
                $added[] = $key;

                continue;
            }

            $kept[$from->name] = true;

            if ($key->name !== $from->name || $this->renamedSpec($from->spec(), $from->columns, $renames) !== $key->spec()) {
                $dropped[] = $from;
                $added[] = $key;
            }
        }

        foreach ($current->foreignKeys as $key) {
            if (! isset($kept[$key->name])) {
                $dropped[] = $key;
            }
        }

        return [$added, $dropped];
    }

    /**
     * A live spec with its column names as they will be after the renames.
     *
     * @param  array<string, mixed>  $spec
     * @param  list<string>  $columns
     * @param  array<string, string>  $renames
     * @return array<string, mixed>
     */
    private function renamedSpec(array $spec, array $columns, array $renames): array
    {
        $spec['columns'] = array_map(static fn (string $name): string => $renames[$name] ?? $name, $columns);

        return $spec;
    }

    /**
     * Whether kept columns change their relative order, or a new column is not appended.
     *
     * @param  list<ColumnDefinition>  $dropped
     */
    private function orderChanged(TableDefinition $current, TableDefinition $desired, array $dropped): bool
    {
        $droppedNames = $this->names($dropped);
        $liveOrder = array_values(array_diff($this->names($current->columns), $droppedNames));
        $desiredLive = [];
        $seenNew = false;

        foreach ($desired->columns as $column) {
            if ($column->isNew()) {
                $seenNew = true;

                continue;
            }

            if ($seenNew) {
                return true;
            }

            $desiredLive[] = (string) $column->originalName;
        }

        return $desiredLive !== $liveOrder;
    }

    /**
     * Index, primary key and foreign key columns must be columns of the desired table.
     *
     * @throws SchemaChangeRejectedException
     */
    private function assertReferencesExist(TableDefinition $desired): void
    {
        $known = $this->names($desired->columns);
        $check = function (array $names, string $subject) use ($known): void {
            foreach ($names as $name) {
                if (! in_array($name, $known, true)) {
                    throw $this->invalid(sprintf('%s uses unknown column “%s”.', $subject, $name));
                }
            }
        };

        $check($desired->primaryKey, 'The primary key');

        foreach ($desired->indexes as $index) {
            if (! $index->locked()) {
                $check($index->columns, sprintf('Index “%s”', $index->name));
            }
        }

        foreach ($desired->foreignKeys as $key) {
            $check($key->columns, sprintf('Foreign key “%s”', $key->name));
        }
    }

    /**
     * @param  list<ColumnDefinition>  $columns
     * @return list<string>
     */
    private function names(array $columns): array
    {
        return array_map(static fn (ColumnDefinition $column): string => $column->name, $columns);
    }

    private function invalid(string $message): SchemaChangeRejectedException
    {
        return new SchemaChangeRejectedException($message, 'invalid_definition');
    }
}
