<?php

declare(strict_types=1);

namespace App\Drivers\MySQL;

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
 * The table designer for MySQL and MariaDB (SchemaEditorInterface), used by MySqlDriver.
 *
 * DDL is not transactional in these engines: plans run statement by statement (the
 * generator puts each table change into one ALTER TABLE where it can).
 */
trait MySqlSchemaEditing
{
    public function readTableDefinition(TableReference $table): ?TableDefinition
    {
        $database = $this->databaseOf($table);
        $info = $this->firstRow(
            'SELECT t.ENGINE, t.TABLE_COLLATION, t.TABLE_COMMENT, c.CHARACTER_SET_NAME
             FROM information_schema.TABLES t
             LEFT JOIN information_schema.COLLATIONS c ON c.COLLATION_NAME = t.TABLE_COLLATION
             WHERE t.TABLE_SCHEMA = '.$this->pdo()->quote($database).' AND t.TABLE_NAME = '.$this->pdo()->quote($table->name)." AND t.TABLE_TYPE = 'BASE TABLE'",
        );

        if ($info === null) {
            return null;
        }

        $reference = new TableReference($table->name, null, $database);
        $indexes = $this->getIndexes($reference);
        $primary = array_values(array_filter($indexes, static fn (IndexInfo $index): bool => $index->primary));

        return new TableDefinition(
            table: $reference,
            columns: $this->designerColumns($reference),
            primaryKey: $primary === [] ? [] : $primary[0]->columns,
            indexes: array_values(array_map($this->designerIndex(...), array_filter($indexes, static fn (IndexInfo $index): bool => ! $index->primary))),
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
            options: new TableOptions(
                comment: $this->nullableString($info[2] ?? null),
                engine: $this->nullableString($info[0] ?? null),
                charset: $this->nullableString($info[3] ?? null),
                collation: $this->nullableString($info[1] ?? null),
            ),
        );
    }

    public function planTableChange(?TableDefinition $current, TableDefinition $desired): SchemaChangePlan
    {
        return $this->schemaGenerator()->plan($current, $desired);
    }

    public function planTableAction(TableReference $table, TableAction $action, ?string $newName, bool $cascade): SchemaChangePlan
    {
        return $this->schemaGenerator()->action(new TableReference($table->name, null, $this->databaseOf($table)), $action, $newName, $cascade);
    }

    public function referencingForeignKeys(TableReference $table): array
    {
        $database = $this->databaseOf($table);
        // REFERENTIAL_CONSTRAINTS filtered by schema stays cheap on MariaDB, unlike a
        // KEY_COLUMN_USAGE scan by referenced table (see getForeignKeys()).
        $constraints = $this->select(
            'SELECT CONSTRAINT_NAME AS name, TABLE_NAME AS source
             FROM information_schema.REFERENTIAL_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = ? AND REFERENCED_TABLE_NAME = ? AND TABLE_NAME <> ?
             ORDER BY TABLE_NAME, CONSTRAINT_NAME',
            [$database, $table->name, $table->name],
        );

        $result = [];

        foreach ($constraints as $constraint) {
            $columns = $this->select(
                'SELECT REFERENCED_COLUMN_NAME AS name FROM information_schema.KEY_COLUMN_USAGE
                 WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? ORDER BY ORDINAL_POSITION',
                [$database, (string) $constraint['source'], (string) $constraint['name']],
            );

            $result[] = new ReferencingForeignKey(
                (string) $constraint['name'],
                new TableReference((string) $constraint['source'], null, $database),
                array_map(static fn (array $row): string => (string) $row['name'], $columns),
            );
        }

        return $result;
    }

    public function schemaEditorInfo(): array
    {
        $generator = $this->schemaGenerator();

        return [
            'types' => $generator->types(),
            'defaultExpressions' => $generator->defaultExpressions(),
            'referentialActions' => $generator->referentialActions(),
            'indexMethods' => $generator->indexMethods(),
            'supportsColumnOrder' => true,
            'supportsAutoIncrement' => true,
            'tableOptions' => ['comment', 'engine', 'charset', 'collation'],
        ];
    }

    protected function schemaDdlIsTransactional(): bool
    {
        return false;
    }

    private function schemaGenerator(): MySqlSchemaGenerator
    {
        return new MySqlSchemaGenerator(
            $this->quoteIdentifier(...),
            fn (string $value): string => $this->literal($value),
            $this->isMariaDb,
            (string) preg_replace('/^.*?(\d+\.\d+\.\d+).*$/s', '$1', (string) $this->serverVersion),
        );
    }

    /**
     * @return list<ColumnDefinition>
     */
    private function designerColumns(TableReference $table): array
    {
        $generation = $this->hasGenerationExpression ? 'GENERATION_EXPRESSION' : 'NULL';
        $rows = $this->select(
            "SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS default_value,
                    EXTRA AS extra, CHARACTER_SET_NAME AS charset, COLLATION_NAME AS collation, COLUMN_COMMENT AS comment,
                    {$generation} AS generation
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
             ORDER BY ORDINAL_POSITION",
            [(string) $table->database, $table->name],
        );

        return array_map(function (array $row): ColumnDefinition {
            $extra = strtolower((string) $row['extra']);
            $generation = $this->nullableString($row['generation']);
            $generated = $generation !== null || preg_match('/\b(virtual|stored|persistent)\b/', $extra) === 1;
            $onUpdate = preg_match('/on update (current_timestamp(?:\(\d*\))?)/', $extra, $match) === 1 ? $match[1] : null;

            return new ColumnDefinition(
                name: (string) $row['name'],
                originalName: (string) $row['name'],
                type: (string) $row['type'],
                nullable: strtoupper((string) $row['nullable']) === 'YES',
                default: $generated ? DefaultValue::none() : $this->designerDefault($row['default_value'], $extra, (string) $row['type']),
                autoIncrement: str_contains($extra, 'auto_increment'),
                comment: $this->nullableString($row['comment']),
                charset: $this->nullableString($row['charset']),
                collation: $this->nullableString($row['collation']),
                onUpdate: $onUpdate,
                generationExpression: $generated ? ($generation ?? '') : null,
                lockReason: $generated ? 'Generated column' : null,
            );
        }, $rows);
    }

    /**
     * The default as the designer sees it.
     *
     * MariaDB 10.2.7+ reports defaults as SQL ('text' quoted, current_timestamp(),
     * NULL); MySQL and older MariaDB report the raw value, with DEFAULT_GENERATED in
     * EXTRA for MySQL 8 expressions.
     */
    private function designerDefault(mixed $value, string $extra, string $type): DefaultValue
    {
        if ($value === null) {
            return DefaultValue::none();
        }

        $value = (string) $value;
        $quotedDefaults = $this->isMariaDb && $this->serverVersionAtLeast('10.2.7');
        $expression = $this->schemaGenerator()->isAllowedExpression($value);

        if ($quotedDefaults) {
            if (strtoupper($value) === 'NULL') {
                return DefaultValue::none();
            }

            if (preg_match("/^'((?:[^']|'')*)'$/s", $value, $match) === 1) {
                return new DefaultValue(DefaultKind::Literal, str_replace(["''", '\\\\'], ["'", '\\'], $match[1]));
            }

            return $expression ? new DefaultValue(DefaultKind::Expression, $value) : new DefaultValue(DefaultKind::Preserved, $value);
        }

        if (str_contains($extra, 'default_generated')) {
            // MySQL 8: CURRENT_TIMESTAMP, or an expression default that needs parentheses.
            return $expression ? new DefaultValue(DefaultKind::Expression, $value) : new DefaultValue(DefaultKind::Preserved, '('.$value.')');
        }

        $temporal = preg_match('/^(timestamp|datetime)/i', $type) === 1;

        return $temporal && $expression && stripos($value, 'current_timestamp') === 0
            ? new DefaultValue(DefaultKind::Expression, $value)
            : new DefaultValue(DefaultKind::Literal, $value);
    }

    /**
     * Prefix-length and expression indexes are kept as they are (locked).
     */
    private function designerIndex(IndexInfo $index): IndexDefinition
    {
        $plain = array_filter($index->columns, static fn (string $column): bool => $column === '(expression)' || preg_match('/\(\d+\)$/', $column) === 1) === [];

        return new IndexDefinition(
            name: $index->name,
            originalName: $index->name,
            columns: $index->columns,
            kind: $index->unique ? IndexKind::Unique : IndexKind::Index,
            method: $index->method,
            lockReason: $plain ? null : 'Expression or prefix index',
        );
    }
}
