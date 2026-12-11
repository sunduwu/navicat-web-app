<?php

declare(strict_types=1);

namespace App\Services\Database\Schema;

use App\Data\Database\Schema\ColumnDefinition;
use App\Data\Database\Schema\SchemaLimits;
use App\Data\Database\Schema\TableDefinition;
use App\Enums\DefaultKind;
use App\Exceptions\Database\SchemaChangeRejectedException;

/**
 * Engine-agnostic checks on a desired table definition: names, references between
 * columns, keys and indexes, sizes, and the type grammar. Engine rules (default
 * expressions, supported changes) are checked by each driver's generator.
 */
final class DefinitionValidator
{
    /**
     * A type name (words), optionally followed by (n) or (n,m). Engines extend it
     * (MySQL: unsigned/zerofill, enum/set lists; PostgreSQL: [] arrays).
     */
    public const TYPE_BASE = '/^[A-Za-z][A-Za-z0-9_ ]*(\(\s*\d+\s*(,\s*\d+\s*)?\))?$/';

    /**
     * @throws SchemaChangeRejectedException
     */
    public function validate(TableDefinition $desired, SchemaLimits $limits, int $maxIdentifierLength, string $typePattern): void
    {
        $this->name($desired->table->name, 'The table', $maxIdentifierLength);

        if ($desired->columns === []) {
            throw $this->invalid('A table needs at least one column.');
        }

        $this->limit(count($desired->columns), $limits->maxColumns, 'columns');
        $this->limit(count($desired->indexes), $limits->maxIndexes, 'indexes');
        $this->limit(count($desired->foreignKeys), $limits->maxForeignKeys, 'foreign keys');

        $columns = [];

        foreach ($desired->columns as $column) {
            $this->name($column->name, 'Every column', $maxIdentifierLength);
            $this->unique($columns, $column->name, 'Column');

            if ($column->isNew() && ($column->locked() || $column->generationExpression !== null)) {
                throw $this->invalid(sprintf('Column “%s”: generated or locked columns cannot be created here.', $column->name));
            }

            // Existing columns keep the type the database reported unless it changes;
            // generators check changed types with checkType().
            if ($column->isNew()) {
                $this->checkType($column, $typePattern);
            }

            if ($column->default->kind === DefaultKind::Preserved && $column->isNew()) {
                throw $this->invalid(sprintf('Column “%s”: only an existing default can be kept as it is.', $column->name));
            }
        }

        $known = array_map(static fn ($column): string => $column->name, $desired->columns);
        $this->references($desired->primaryKey, $known, 'The primary key');

        if (count(array_unique($desired->primaryKey)) !== count($desired->primaryKey)) {
            throw $this->invalid('The primary key lists a column more than once.');
        }

        $indexes = [];

        foreach ($desired->indexes as $index) {
            $this->name($index->name, 'Every index', $maxIdentifierLength);
            $this->unique($indexes, $index->name, 'Index');

            if ($index->originalName === null && ($index->locked() || $index->definition !== null)) {
                throw $this->invalid(sprintf('Index “%s”: expression, prefix and partial indexes cannot be created here.', $index->name));
            }

            if (! $index->locked()) {
                if ($index->columns === []) {
                    throw $this->invalid(sprintf('Index “%s” needs at least one column.', $index->name));
                }

                $this->references($index->columns, $known, sprintf('Index “%s”', $index->name));
            }
        }

        $keys = [];

        foreach ($desired->foreignKeys as $key) {
            $this->name($key->name, 'Every foreign key', $maxIdentifierLength);
            $this->unique($keys, $key->name, 'Foreign key');
            $this->name($key->referencedTable, sprintf('Foreign key “%s”: the referenced table', $key->name), $maxIdentifierLength);

            if ($key->columns === [] || count($key->columns) !== count($key->referencedColumns)) {
                throw $this->invalid(sprintf('Foreign key “%s” needs the same number of columns on both sides.', $key->name));
            }

            $this->references($key->columns, $known, sprintf('Foreign key “%s”', $key->name));

            foreach ($key->referencedColumns as $referenced) {
                $this->name($referenced, sprintf('Foreign key “%s”: every referenced column', $key->name), $maxIdentifierLength);
            }
        }
    }

    /**
     * A type written in the designer must match the engine's type grammar: it is
     * emitted as a token, never as SQL.
     *
     * @throws SchemaChangeRejectedException
     */
    public function checkType(ColumnDefinition $column, string $typePattern): void
    {
        if (preg_match($typePattern, trim($column->type)) !== 1) {
            throw $this->invalid(sprintf('Column “%s” has an invalid type “%s”.', $column->name, $column->type));
        }
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    private function name(string $name, string $subject, int $maxLength): void
    {
        if (trim($name) === '') {
            throw $this->invalid(sprintf('%s needs a name.', $subject));
        }

        if (mb_strlen($name) > $maxLength) {
            throw $this->invalid(sprintf('Name “%s” is longer than %d characters.', $name, $maxLength));
        }
    }

    /**
     * @param  array<string, true>  $seen
     *
     * @throws SchemaChangeRejectedException
     */
    private function unique(array &$seen, string $name, string $subject): void
    {
        $key = mb_strtolower($name);

        if (isset($seen[$key])) {
            throw $this->invalid(sprintf('%s “%s” appears more than once.', $subject, $name));
        }

        $seen[$key] = true;
    }

    /**
     * @param  list<string>  $names
     * @param  list<string>  $known
     *
     * @throws SchemaChangeRejectedException
     */
    private function references(array $names, array $known, string $subject): void
    {
        foreach ($names as $name) {
            if (! in_array($name, $known, true)) {
                throw $this->invalid(sprintf('%s uses unknown column “%s”.', $subject, $name));
            }
        }
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    private function limit(int $count, int $max, string $what): void
    {
        if ($count > $max) {
            throw $this->invalid(sprintf('At most %d %s are allowed in one table.', $max, $what));
        }
    }

    private function invalid(string $message): SchemaChangeRejectedException
    {
        return new SchemaChangeRejectedException($message, 'invalid_definition');
    }
}
