<?php

declare(strict_types=1);

namespace App\Drivers\PostgreSQL;

use App\Data\Database\Metadata\ColumnInfo;
use App\Data\Database\Metadata\ForeignKeyInfo;
use App\Data\Database\Metadata\IndexInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Schema\ColumnDefinition;
use App\Data\Database\Schema\DefaultValue;
use App\Data\Database\Schema\ForeignKeyDefinition;
use App\Data\Database\Schema\IndexDefinition;
use App\Data\Database\Schema\ReferencingForeignKey;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\TableDefinition;
use App\Data\Database\Schema\TableOptions;
use App\Enums\DefaultKind;
use App\Enums\IndexKind;
use App\Enums\TableAction;

/**
 * The table designer for PostgreSQL (SchemaEditorInterface), used by PostgreSqlDriver.
 * DDL is transactional: every plan runs in one transaction.
 */
trait PostgreSqlSchemaEditing
{
    public function readTableDefinition(TableReference $table): ?TableDefinition
    {
        [$schema, $name] = $this->resolve($table);
        $relation = $this->select(
            "SELECT c.oid::text AS oid, obj_description(c.oid, 'pg_class') AS comment
             FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relname = ? AND c.relkind IN ('r', 'p')",
            [$schema, $name],
        );

        if ($relation === []) {
            return null;
        }

        $oid = (string) $relation[0]['oid'];
        $reference = new TableReference($name, $schema, $this->currentDatabase);
        $columnInfo = $this->getColumns($reference);
        $columnNames = array_map(static fn (ColumnInfo $column): string => $column->name, $columnInfo);
        $indexes = $this->getIndexes($reference);
        $primary = array_values(array_filter($indexes, static fn (IndexInfo $index): bool => $index->primary));
        $constraints = [];
        $checks = [];

        foreach ($this->select(
            "SELECT conname AS name, contype AS type, pg_get_constraintdef(oid) AS definition
             FROM pg_constraint WHERE conrelid = ?::oid AND contype IN ('u', 'x', 'c') ORDER BY conname",
            [$oid],
        ) as $row) {
            if ($row['type'] === 'c') {
                $checks[] = sprintf('%s: %s', $row['name'], $row['definition']);
            } else {
                $constraints[(string) $row['name']] = (string) $row['type'];
            }
        }

        return new TableDefinition(
            table: $reference,
            columns: array_map($this->designerColumn(...), $columnInfo),
            primaryKey: $primary === [] ? [] : $this->unquotedIndexColumns($primary[0]),
            indexes: array_values(array_map(
                fn (IndexInfo $index): IndexDefinition => $this->designerIndex($index, $columnNames, $constraints[$index->name] ?? null),
                array_filter($indexes, static fn (IndexInfo $index): bool => ! $index->primary),
            )),
            foreignKeys: array_map(static fn (ForeignKeyInfo $key): ForeignKeyDefinition => new ForeignKeyDefinition(
                $key->name,
                $key->name,
                $key->columns,
                $key->referencedTable->schema,
                $key->referencedTable->name,
                $key->referencedColumns,
                $key->onUpdate,
                $key->onDelete,
            ), $this->getForeignKeys($reference)),
            options: new TableOptions(comment: is_string($relation[0]['comment']) ? $relation[0]['comment'] : null),
            primaryKeyName: $primary === [] ? null : $primary[0]->name,
            checkConstraints: $checks,
        );
    }

    public function planTableChange(?TableDefinition $current, TableDefinition $desired): SchemaChangePlan
    {
        return $this->schemaGenerator()->plan($current, $desired, $current === null ? [] : $this->referencingForeignKeys($current->table));
    }

    public function planTableAction(TableReference $table, TableAction $action, ?string $newName, bool $cascade): SchemaChangePlan
    {
        [$schema, $name] = $this->resolve($table);

        return $this->schemaGenerator()->action(new TableReference($name, $schema, $this->currentDatabase), $action, $newName, $cascade);
    }

    public function referencingForeignKeys(TableReference $table): array
    {
        [$schema, $name] = $this->resolve($table);
        $rows = $this->select(
            "SELECT con.conname AS name, n.nspname AS schema, t.relname AS source,
                    (SELECT string_agg(a.attname, chr(31) ORDER BY k.ord)
                       FROM unnest(con.confkey) WITH ORDINALITY AS k(attnum, ord)
                       JOIN pg_attribute a ON a.attrelid = con.confrelid AND a.attnum = k.attnum) AS columns
             FROM pg_constraint con
             JOIN pg_class t ON t.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = t.relnamespace
             JOIN pg_class ft ON ft.oid = con.confrelid
             JOIN pg_namespace fn ON fn.oid = ft.relnamespace
             WHERE con.contype = 'f' AND fn.nspname = ? AND ft.relname = ? AND con.conrelid <> con.confrelid
             ORDER BY n.nspname, t.relname, con.conname",
            [$schema, $name],
        );

        return array_map(fn (array $row): ReferencingForeignKey => new ReferencingForeignKey(
            (string) $row['name'],
            new TableReference((string) $row['source'], (string) $row['schema'], $this->currentDatabase),
            is_string($row['columns']) ? explode(chr(31), $row['columns']) : [],
        ), $rows);
    }

    public function schemaEditorInfo(): array
    {
        $generator = $this->schemaGenerator();

        return [
            'types' => $generator->types(),
            'defaultExpressions' => $generator->defaultExpressions(),
            'referentialActions' => $generator->referentialActions(),
            'indexMethods' => $generator->indexMethods(),
            'supportsColumnOrder' => false,
            'supportsAutoIncrement' => $generator->supportsAutoIncrement(),
            'tableOptions' => ['comment'],
        ];
    }

    protected function schemaGenerator(): PostgreSqlSchemaGenerator
    {
        return new PostgreSqlSchemaGenerator($this->quoteIdentifier(...), fn (string $value): string => $this->literal($value), $this->versionNum);
    }

    private function designerColumn(ColumnInfo $column): ColumnDefinition
    {
        $generated = $column->generationExpression !== null;
        $default = $column->defaultExpression;
        $serial = $default !== null && str_starts_with($default, 'nextval(');

        return new ColumnDefinition(
            name: $column->name,
            originalName: $column->name,
            type: $column->dataType,
            nullable: $column->nullable,
            default: match (true) {
                $generated, $default === null => DefaultValue::none(),
                $serial => new DefaultValue(DefaultKind::Preserved, $default),
                default => $this->designerDefault($default),
            },
            autoIncrement: $column->autoIncrement,
            comment: $column->comment,
            collation: $column->collation,
            generationExpression: $column->generationExpression,
            lockReason: $generated ? 'Generated column' : null,
        );
    }

    /**
     * 'text'::type is a literal; allowlisted expressions stay expressions; anything else
     * is kept exactly as read.
     */
    protected function designerDefault(string $default): DefaultValue
    {
        if (preg_match("/^'((?:[^']|'')*)'(?:::[A-Za-z_][A-Za-z0-9_ ]*(?:\(\d+(?:,\d+)?\))?(?:\[\])*)?$/s", $default, $match) === 1) {
            return new DefaultValue(DefaultKind::Literal, str_replace("''", "'", $match[1]));
        }

        return $this->schemaGenerator()->isAllowedExpression($default)
            ? new DefaultValue(DefaultKind::Expression, $default)
            : new DefaultValue(DefaultKind::Preserved, $default);
    }

    /**
     * Index columns come from pg_get_indexdef(), which quotes names that need it
     * ("userId", "user"); the designer works with bare names.
     *
     * @return list<string>
     */
    private function unquotedIndexColumns(IndexInfo $index): array
    {
        return array_map(static fn (string $column): string => preg_match('/^"((?:[^"]|"")*)"$/', $column, $match) === 1 ? str_replace('""', '"', $match[1]) : $column, $index->columns);
    }

    /**
     * @param  list<string>  $columnNames
     * @param  string|null  $constraint  'u' (UNIQUE constraint), 'x' (exclusion) or null (plain index).
     */
    private function designerIndex(IndexInfo $index, array $columnNames, ?string $constraint): IndexDefinition
    {
        $columns = $this->unquotedIndexColumns($index);
        $plain = $columns !== [] && array_diff($columns, $columnNames) === [];
        $lockReason = match (true) {
            $constraint === 'x' => 'Exclusion constraint',
            $index->predicate !== null => 'Partial index',
            ! $plain => 'Expression index',
            default => null,
        };

        return new IndexDefinition(
            name: $index->name,
            originalName: $index->name,
            columns: $columns,
            kind: $index->unique ? IndexKind::Unique : IndexKind::Index,
            method: $index->method === null ? null : strtolower($index->method),
            constraint: $constraint !== null,
            lockReason: $lockReason,
        );
    }
}
