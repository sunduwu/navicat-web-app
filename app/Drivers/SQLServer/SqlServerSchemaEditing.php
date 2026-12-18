<?php

declare(strict_types=1);

namespace App\Drivers\SQLServer;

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
use App\Exceptions\Database\SchemaChangeRejectedException;

/**
 * The table designer for SQL Server (SchemaEditorInterface), used by SqlServerDriver.
 * DDL is transactional: every plan runs in one transaction. Plans use two-part names,
 * so they are made only for tables of the connection's database.
 */
trait SqlServerSchemaEditing
{
    public function readTableDefinition(TableReference $table): ?TableDefinition
    {
        $reference = $this->designerTable($table);
        $qualified = $this->qualifiedTableName($reference);
        $exists = $this->select("SELECT CAST(ep.value AS nvarchar(4000)) AS comment, CASE WHEN o.object_id IS NULL THEN 0 ELSE 1 END AS found
             FROM (SELECT OBJECT_ID(?, 'U') AS id) t
             LEFT JOIN sys.objects o ON o.object_id = t.id
             LEFT JOIN sys.extended_properties ep ON ep.class = 1 AND ep.major_id = o.object_id AND ep.minor_id = 0 AND ep.name = 'MS_Description'", [$qualified]);

        if ($exists === [] || (int) $exists[0]['found'] !== 1) {
            return null;
        }

        $columns = $this->getColumns($reference);
        $indexes = $this->getIndexes($reference);
        $primary = array_values(array_filter($indexes, static fn (IndexInfo $index): bool => $index->primary));
        $constraints = array_map(static fn (array $row): string => (string) $row['name'], $this->select("SELECT name FROM sys.key_constraints WHERE parent_object_id = OBJECT_ID(?) AND type = 'UQ'", [$qualified]));
        $checks = array_map(
            static fn (array $row): string => sprintf('%s: %s', $row['name'], $row['definition']),
            $this->select('SELECT name, definition FROM sys.check_constraints WHERE parent_object_id = OBJECT_ID(?) ORDER BY name', [$qualified]),
        );

        return new TableDefinition(
            table: $reference,
            columns: array_map($this->designerColumn(...), $columns),
            primaryKey: $primary === [] ? [] : $primary[0]->columns,
            indexes: array_values(array_map(
                fn (IndexInfo $index): IndexDefinition => $this->designerIndex($index, in_array($index->name, $constraints, true)),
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
            options: new TableOptions(comment: is_string($exists[0]['comment']) ? $exists[0]['comment'] : null),
            primaryKeyName: $primary === [] ? null : $primary[0]->name,
            checkConstraints: $checks,
        );
    }

    public function planTableChange(?TableDefinition $current, TableDefinition $desired): SchemaChangePlan
    {
        $this->designerTable($desired->table);

        if ($current === null) {
            return $this->schemaGenerator()->plan(null, $desired);
        }

        $table = $this->designerTable($current->table);
        $defaults = [];

        foreach ($this->select(
            'SELECT c.name AS column_name, dc.name AS constraint_name FROM sys.default_constraints dc
             JOIN sys.columns c ON c.object_id = dc.parent_object_id AND c.column_id = dc.parent_column_id
             WHERE dc.parent_object_id = OBJECT_ID(?)',
            [$this->qualifiedTableName($table)],
        ) as $row) {
            $defaults[(string) $row['column_name']] = (string) $row['constraint_name'];
        }

        return $this->schemaGenerator()->plan($current, $desired, $this->referencingForeignKeys($table), $defaults);
    }

    public function planTableAction(TableReference $table, TableAction $action, ?string $newName, bool $cascade): SchemaChangePlan
    {
        return $this->schemaGenerator()->action($this->designerTable($table), $action, $newName, $cascade);
    }

    public function referencingForeignKeys(TableReference $table): array
    {
        $reference = $this->designerTable($table);
        $rows = $this->select(
            'SELECT fk.name, s.name AS source_schema, t.name AS source_table,
                    (SELECT STRING_AGG(c.name, NCHAR(31)) WITHIN GROUP (ORDER BY fkc.constraint_column_id)
                       FROM sys.foreign_key_columns fkc
                       JOIN sys.columns c ON c.object_id = fkc.referenced_object_id AND c.column_id = fkc.referenced_column_id
                      WHERE fkc.constraint_object_id = fk.object_id) AS columns
             FROM sys.foreign_keys fk
             JOIN sys.objects t ON t.object_id = fk.parent_object_id
             JOIN sys.schemas s ON s.schema_id = t.schema_id
             WHERE fk.referenced_object_id = OBJECT_ID(?) AND fk.parent_object_id <> fk.referenced_object_id
             ORDER BY s.name, t.name, fk.name',
            [$this->qualifiedTableName($reference)],
        );

        return array_map(fn (array $row): ReferencingForeignKey => new ReferencingForeignKey(
            (string) $row['name'],
            new TableReference((string) $row['source_table'], (string) $row['source_schema'], $reference->database),
            is_string($row['columns']) ? explode("\u{1F}", $row['columns']) : [],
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
            'supportsAutoIncrement' => true,
            'tableOptions' => ['comment'],
        ];
    }

    private function schemaGenerator(): SqlServerSchemaGenerator
    {
        return new SqlServerSchemaGenerator($this->quoteIdentifier(...), fn (string $value): string => $this->literal($value));
    }

    /**
     * The table with its schema and database filled in; one of another database is refused
     * (plans use two-part names, run on this connection).
     *
     * @throws SchemaChangeRejectedException
     */
    private function designerTable(TableReference $table): TableReference
    {
        $database = $table->database ?? $this->currentDatabase;

        if (strcasecmp($database, $this->currentDatabase) !== 0) {
            throw new SchemaChangeRejectedException(sprintf('Open the database “%s” to change its tables.', $database), 'unsupported_change');
        }

        return new TableReference($table->name, $table->schema ?? $this->currentSchema, $this->currentDatabase);
    }

    private function designerColumn(ColumnInfo $column): ColumnDefinition
    {
        $computed = $column->generationExpression !== null;

        return new ColumnDefinition(
            name: $column->name,
            originalName: $column->name,
            type: $column->dataType,
            nullable: $column->nullable,
            default: $computed || $column->defaultExpression === null ? DefaultValue::none() : $this->designerDefault($column->defaultExpression),
            autoIncrement: $column->autoIncrement,
            comment: $column->comment,
            collation: $column->collation,
            generationExpression: $column->generationExpression,
            lockReason: $computed ? 'Computed column' : null,
        );
    }

    /**
     * SQL Server keeps a default as written inside parentheses: (N'x'), ((0)), (getdate()).
     * A string is a literal, an allowed expression stays one, anything else is kept as read.
     */
    private function designerDefault(string $default): DefaultValue
    {
        $inner = $default;

        while (preg_match('/^\((.*)\)$/s', $inner, $match) === 1 && $this->balanced($match[1])) {
            $inner = $match[1];
        }

        if (preg_match("/^N?'((?:[^']|'')*)'$/s", $inner, $match) === 1) {
            return new DefaultValue(DefaultKind::Literal, str_replace("''", "'", $match[1]));
        }

        if (strtoupper($inner) === 'NULL') {
            return DefaultValue::null();
        }

        return $this->schemaGenerator()->isAllowedExpression($inner)
            ? new DefaultValue(DefaultKind::Expression, $inner)
            : new DefaultValue(DefaultKind::Preserved, $default);
    }

    /**
     * Whether the parentheses of a text pair up (outside string literals).
     */
    private function balanced(string $text): bool
    {
        $depth = 0;
        $quoted = false;

        foreach (str_split($text) as $character) {
            if ($character === "'") {
                $quoted = ! $quoted;
            } elseif (! $quoted && $character === '(') {
                $depth++;
            } elseif (! $quoted && $character === ')' && --$depth < 0) {
                return false;
            }
        }

        return $depth === 0;
    }

    private function designerIndex(IndexInfo $index, bool $constraint): IndexDefinition
    {
        $method = strtoupper((string) $index->method);

        return new IndexDefinition(
            name: $index->name,
            originalName: $index->name,
            columns: $index->columns,
            kind: $index->unique ? IndexKind::Unique : IndexKind::Index,
            // NONCLUSTERED is the default of a new index: shown as no choice.
            method: $method === 'CLUSTERED' ? 'CLUSTERED' : null,
            constraint: $constraint,
            lockReason: match (true) {
                $index->predicate !== null => 'Filtered index',
                $index->included !== [] => 'Index with included columns',
                ! in_array($method, ['CLUSTERED', 'NONCLUSTERED'], true) => ucfirst(strtolower(str_replace('_', ' ', $method))).' index',
                default => null,
            },
        );
    }
}
