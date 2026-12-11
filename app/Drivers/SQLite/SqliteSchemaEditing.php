<?php

declare(strict_types=1);

namespace App\Drivers\SQLite;

use App\Data\Database\Metadata\ForeignKeyInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\QueryResult;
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
 * The table designer for SQLite (SchemaEditorInterface), used by SqliteDriver.
 *
 * DDL is transactional; changes ALTER TABLE cannot make rebuild the table (see
 * SqliteSchemaGenerator). Foreign key names are not stored by SQLite: they are named
 * fk_<table>_<id> as in getForeignKeys().
 */
trait SqliteSchemaEditing
{
    public function readTableDefinition(TableReference $table): ?TableDefinition
    {
        $database = $this->databaseOf($table);
        $master = $this->qualifiedMaster($database);
        $sql = $this->select("SELECT sql FROM {$master} WHERE type = 'table' AND name = ?", [$table->name]);

        if ($sql === [] || ! is_string($sql[0]['sql'])) {
            return null;
        }

        $originalSql = $sql[0]['sql'];
        $reference = new TableReference($table->name, null, $database);
        $rows = $this->select(
            'SELECT name, type, "notnull" AS not_null, dflt_value, pk, hidden FROM pragma_table_xinfo(?, ?) ORDER BY cid',
            [$table->name, $database],
        );
        $generated = [];

        foreach ($this->getColumns($reference) as $info) {
            if ($info->generationExpression !== null) {
                $generated[$info->name] = $info->generationExpression;
            }
        }

        $primary = array_values(array_filter($rows, static fn (array $row): bool => (int) $row['pk'] > 0));
        usort($primary, static fn (array $a, array $b): int => (int) $a['pk'] <=> (int) $b['pk']);
        $primaryKey = array_map(static fn (array $row): string => (string) $row['name'], $primary);
        $autoIncrement = count($primaryKey) === 1 && preg_match('/\bAUTOINCREMENT\b/i', $this->withoutQuotes($originalSql)) === 1;

        $columns = array_map(function (array $row) use ($generated, $primaryKey, $autoIncrement): ColumnDefinition {
            $name = (string) $row['name'];
            $isGenerated = isset($generated[$name]) || in_array((int) $row['hidden'], [2, 3], true);

            return new ColumnDefinition(
                name: $name,
                originalName: $name,
                type: (string) $row['type'],
                nullable: (int) $row['not_null'] === 0,
                default: $isGenerated ? DefaultValue::none() : $this->designerDefault(is_string($row['dflt_value']) ? $row['dflt_value'] : null),
                autoIncrement: $autoIncrement && $primaryKey === [$name],
                generationExpression: $isGenerated ? ($generated[$name] ?? '') : null,
                lockReason: $isGenerated ? 'Generated column' : null,
            );
        }, $rows);

        return new TableDefinition(
            table: $reference,
            columns: $columns,
            primaryKey: $primaryKey,
            indexes: $this->designerIndexes($reference, $master),
            foreignKeys: array_map(static fn (ForeignKeyInfo $key): ForeignKeyDefinition => new ForeignKeyDefinition(
                $key->name,
                $key->name,
                $key->columns,
                null,
                $key->referencedTable->name,
                $key->referencedColumns,
                $key->onUpdate,
                $key->onDelete,
            ), $this->getForeignKeys($reference)),
            options: new TableOptions,
            originalSql: $originalSql,
        );
    }

    public function planTableChange(?TableDefinition $current, TableDefinition $desired): SchemaChangePlan
    {
        $triggers = [];

        if ($current !== null) {
            $master = $this->qualifiedMaster($this->databaseOf($current->table));
            $rows = $this->select("SELECT sql FROM {$master} WHERE type = 'trigger' AND tbl_name = ? AND sql IS NOT NULL ORDER BY name", [$current->table->name]);
            $triggers = array_map(static fn (array $row): string => (string) $row['sql'], $rows);
        }

        return $this->schemaGenerator()->plan($current, $desired, $triggers, $current === null ? [] : $this->referencingForeignKeys($current->table));
    }

    public function planTableAction(TableReference $table, TableAction $action, ?string $newName, bool $cascade): SchemaChangePlan
    {
        return $this->schemaGenerator()->action(new TableReference($table->name, null, $this->databaseOf($table)), $action, $newName, $cascade);
    }

    public function referencingForeignKeys(TableReference $table): array
    {
        $database = $this->databaseOf($table);
        $master = $this->qualifiedMaster($database);
        $rows = $this->select(
            "SELECT m.name AS source, f.id AS id, f.\"to\" AS ref_column
             FROM {$master} m JOIN pragma_foreign_key_list(m.name, ?) f
             WHERE m.type = 'table' AND f.\"table\" = ? COLLATE NOCASE AND m.name <> ?
             ORDER BY m.name, f.id, f.seq",
            [$database, $table->name, $table->name],
        );

        /** @var array<string, ReferencingForeignKey> $keys */
        $keys = [];

        foreach ($rows as $row) {
            $name = sprintf('fk_%s_%d', $row['source'], (int) $row['id']);
            $previous = $keys[$name] ?? null;
            $keys[$name] = new ReferencingForeignKey(
                $name,
                new TableReference((string) $row['source'], null, $database),
                [...($previous === null ? [] : $previous->referencedColumns), ...(is_string($row['ref_column']) ? [$row['ref_column']] : [])],
            );
        }

        return array_values($keys);
    }

    public function schemaEditorInfo(): array
    {
        $generator = $this->schemaGenerator();

        return [
            'types' => $generator->types(),
            'defaultExpressions' => $generator->defaultExpressions(),
            'referentialActions' => $generator->referentialActions(),
            'indexMethods' => [],
            'supportsColumnOrder' => true,
            'supportsAutoIncrement' => true,
            'tableOptions' => [],
        ];
    }

    protected function runsOutsideTransaction(string $statement): bool
    {
        return SqliteSchemaGenerator::runsOutsideTransaction($statement);
    }

    protected function schemaStatementProblem(string $statement, QueryResult $result): ?string
    {
        if (str_starts_with($statement, 'PRAGMA') && str_contains($statement, 'foreign_key_check') && $result->rows !== []) {
            return sprintf('The rows would break %d foreign key reference(s), so nothing was changed.', count($result->rows));
        }

        return null;
    }

    private function schemaGenerator(): SqliteSchemaGenerator
    {
        return new SqliteSchemaGenerator(
            $this->quoteIdentifier(...),
            fn (string $value): string => $this->literal($value),
            (string) preg_replace('/^.*?(\d+\.\d+\.\d+).*$/s', '$1', (string) $this->serverVersion),
        );
    }

    private function designerDefault(?string $default): DefaultValue
    {
        if ($default === null) {
            return DefaultValue::none();
        }

        if (strtoupper($default) === 'NULL') {
            return DefaultValue::null();
        }

        if (preg_match("/^'((?:[^']|'')*)'$/s", $default, $match) === 1) {
            return new DefaultValue(DefaultKind::Literal, str_replace("''", "'", $match[1]));
        }

        return $this->schemaGenerator()->isAllowedExpression($default)
            ? new DefaultValue(DefaultKind::Expression, $default)
            : new DefaultValue(DefaultKind::Preserved, $default);
    }

    /**
     * Indexes other than the primary key's. UNIQUE constraints of the table definition
     * (origin "u") are constraints; partial and expression indexes are locked and keep
     * their CREATE INDEX statement.
     *
     * @return list<IndexDefinition>
     */
    private function designerIndexes(TableReference $table, string $master): array
    {
        $result = [];
        $database = (string) $table->database;

        foreach ($this->select(
            'SELECT name, "unique" AS is_unique, origin, partial FROM pragma_index_list(?, ?) ORDER BY name',
            [$table->name, $database],
        ) as $index) {
            if ($index['origin'] === 'pk') {
                continue;
            }

            $name = (string) $index['name'];
            $columns = $this->select('SELECT name FROM pragma_index_info(?, ?) ORDER BY seqno', [$name, $database]);
            $expression = array_filter($columns, static fn (array $column): bool => $column['name'] === null) !== [];
            $lockReason = match (true) {
                (int) $index['partial'] === 1 => 'Partial index',
                $expression => 'Expression index',
                default => null,
            };
            $definition = null;

            if ($lockReason !== null) {
                $sql = $this->select("SELECT sql FROM {$master} WHERE type = 'index' AND name = ?", [$name]);
                $definition = is_string($sql[0]['sql'] ?? null) ? $sql[0]['sql'] : null;
            }

            $result[] = new IndexDefinition(
                name: $name,
                originalName: $name,
                columns: array_map(static fn (array $column): string => $column['name'] === null ? '(expression)' : (string) $column['name'], $columns),
                kind: (int) $index['is_unique'] === 1 ? IndexKind::Unique : IndexKind::Index,
                constraint: $index['origin'] === 'u',
                lockReason: $lockReason,
                definition: $definition,
            );
        }

        return $result;
    }

    private function withoutQuotes(string $sql): string
    {
        return (string) preg_replace('/"(?:[^"]|"")*"|\'(?:[^\']|\'\')*\'|`(?:[^`]|``)*`|\[[^\]]*\]/', '""', $sql);
    }
}
