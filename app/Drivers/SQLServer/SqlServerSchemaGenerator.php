<?php

declare(strict_types=1);

namespace App\Drivers\SQLServer;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Schema\ColumnDefinition;
use App\Data\Database\Schema\ForeignKeyDefinition;
use App\Data\Database\Schema\IndexDefinition;
use App\Data\Database\Schema\ReferencingForeignKey;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\SchemaWarning;
use App\Data\Database\Schema\TableDefinition;
use App\Enums\TableAction;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Services\Database\Schema\SchemaGenerator;
use App\Services\Database\Schema\TableChanges;

/**
 * DDL for the SQL Server table designer. DDL is transactional: the driver runs a plan
 * in one transaction, so it applies entirely or not at all.
 *
 * - Defaults are named constraints (DF_<table>_<column>); a live one is dropped by its
 *   real name before its column changes type, loses its default or is dropped.
 * - ALTER COLUMN restates type, collation and nullability. Indexes, unique keys and
 *   foreign keys of this table that use the column are dropped before and made again
 *   after (SQL Server refuses to alter a column they use).
 * - Renames use sp_rename (columns, indexes, constraints, the table).
 * - The identity property of an existing column cannot change in place: refused.
 * - Statements use two-part names: the plan runs on a connection to the table's database.
 */
final class SqlServerSchemaGenerator extends SchemaGenerator
{
    private const TYPE_PATTERN = '/^[A-Za-z][A-Za-z0-9_ ]*(?:\(\s*(?:\d+|max)\s*(?:,\s*\d+\s*)?\))?$/i';

    private const INDEX_METHODS = ['CLUSTERED', 'NONCLUSTERED'];

    private const EXPRESSIONS = [
        'getdate()', 'getutcdate()', 'sysdatetime()', 'sysutcdatetime()', 'sysdatetimeoffset()', 'newid()', 'newsequentialid()',
    ];

    public function types(): array
    {
        return [
            'int', 'bigint', 'smallint', 'tinyint', 'bit', 'decimal(18,2)', 'numeric(18,2)', 'money', 'float', 'real',
            'nvarchar(255)', 'nvarchar(max)', 'varchar(255)', 'varchar(max)', 'nchar(10)', 'char(10)',
            'date', 'time(7)', 'datetime2(7)', 'datetimeoffset(7)', 'datetime', 'smalldatetime',
            'uniqueidentifier', 'varbinary(max)', 'xml',
        ];
    }

    public function defaultExpressions(): array
    {
        return ['getdate()', 'sysdatetime()', 'sysutcdatetime()', 'CURRENT_TIMESTAMP', 'newid()', 'newsequentialid()', 'NULL', '0', '1'];
    }

    /**
     * SQL Server has no RESTRICT: NO ACTION is its refusal rule.
     */
    public function referentialActions(): array
    {
        return ['NO ACTION', 'CASCADE', 'SET NULL', 'SET DEFAULT'];
    }

    /**
     * @return list<string>
     */
    public function indexMethods(): array
    {
        return self::INDEX_METHODS;
    }

    /**
     * @param  list<ReferencingForeignKey>  $referencing  Foreign keys of other tables that reference this one (the server refuses to drop what they use).
     * @param  array<string, string>  $defaults  Names of the live default constraints, by live column name.
     *
     * @throws SchemaChangeRejectedException
     */
    public function plan(?TableDefinition $current, TableDefinition $desired, array $referencing = [], array $defaults = []): SchemaChangePlan
    {
        $desired = $this->withKeyColumnsNotNull($desired);
        $changes = $this->changes($current, $desired);
        $this->assertOptions($desired);

        if ($changes->create) {
            return new SchemaChangePlan($this->createTable($desired), [], true);
        }

        if ($changes->isEmpty()) {
            return new SchemaChangePlan([], [], true);
        }

        if ($changes->orderChanged) {
            throw new SchemaChangeRejectedException('SQL Server cannot reorder columns. New columns are added at the end.', 'unsupported_change');
        }

        $warnings = $this->warnings($changes);
        $statements = $this->alterStatements($changes, $defaults, $warnings);

        return new SchemaChangePlan($statements, $warnings, true);
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    public function action(TableReference $table, TableAction $action, ?string $newName, bool $cascade): SchemaChangePlan
    {
        $qualified = $this->qualified($table->schema, $table->name);

        return match ($action) {
            TableAction::Rename => new SchemaChangePlan([$this->rename($qualified, $this->newTableName((string) $newName, $table->name), 'OBJECT')], [], true),
            TableAction::Truncate => $cascade
                ? throw new SchemaChangeRejectedException('SQL Server cannot truncate with cascade: it refuses to truncate a table that foreign keys reference.', 'unsupported_change')
                : new SchemaChangePlan([sprintf('TRUNCATE TABLE %s', $qualified)], [new SchemaWarning('truncate', 'Every row of the table will be deleted.', true)], true),
            TableAction::Drop => new SchemaChangePlan([sprintf('DROP TABLE %s', $qualified)], [new SchemaWarning('drop_table', 'The table and all its data will be dropped.', true)], true),
        };
    }

    protected function typePattern(): string
    {
        return self::TYPE_PATTERN;
    }

    protected function maxIdentifierLength(): int
    {
        return 128;
    }

    protected function normalizeExpression(string $expression): ?string
    {
        $lower = strtolower((string) preg_replace('/\s+/', '', $expression));

        return match (true) {
            in_array($lower, self::EXPRESSIONS, true) => $lower,
            $lower === 'current_timestamp' => 'CURRENT_TIMESTAMP',
            // T-SQL has no TRUE/FALSE: a bit default is 1 or 0.
            $lower === 'true' => '1',
            $lower === 'false' => '0',
            default => $this->commonExpression($expression),
        };
    }

    /**
     * @param  array<string, string>  $defaults
     * @param  list<SchemaWarning>  $warnings
     * @return list<string>
     *
     * @throws SchemaChangeRejectedException
     */
    private function alterStatements(TableChanges $changes, array $defaults, array &$warnings): array
    {
        $current = $changes->current ?? throw new SchemaChangeRejectedException('Nothing to alter.', 'invalid_definition');
        $desired = $changes->desired;
        $schema = $current->table->schema;
        $table = $this->qualified($schema, $current->table->name);
        $alter = static fn (string $clause): string => sprintf('ALTER TABLE %s %s', $table, $clause);
        $tableName = $changes->renameTableTo ?? $current->table->name;

        // Live columns whose ALTER COLUMN runs (type, collation or nullability).
        $rebuilt = [];

        foreach ($changes->changedColumns as ['from' => $from, 'to' => $to]) {
            if ($from->autoIncrement !== $to->autoIncrement) {
                throw new SchemaChangeRejectedException('SQL Server cannot change the identity of an existing column.', 'unsupported_change');
            }

            if ($this->normalizeType($from->type) !== $this->normalizeType($to->type) || $from->collation !== $to->collation || $from->nullable !== $to->nullable) {
                $rebuilt[] = (string) $from->originalName;
            }
        }

        $uses = static fn (array $columns): bool => array_intersect($columns, $rebuilt) !== [];

        // Indexes and foreign keys kept by the save but standing on a rebuilt column: made again.
        $droppedIndexes = $changes->droppedIndexes;
        $addedIndexes = $changes->addedIndexes;
        $renamedIndexes = [];

        foreach ($current->indexes as $index) {
            if (in_array($index, $changes->droppedIndexes, true) || ! $uses($index->columns)) {
                continue;
            }

            foreach ($desired->indexes as $kept) {
                if ($kept->originalName === $index->name && ! in_array($kept, $changes->addedIndexes, true)) {
                    $droppedIndexes[] = $index;
                    $addedIndexes[] = $kept;
                }
            }
        }

        foreach ($changes->renamedIndexes as $pair) {
            if (! in_array($pair['from'], $droppedIndexes, true)) {
                $renamedIndexes[] = $pair;
            }
        }

        $droppedKeys = $changes->droppedForeignKeys;
        $addedKeys = $changes->addedForeignKeys;

        foreach ($current->foreignKeys as $key) {
            if (in_array($key, $changes->droppedForeignKeys, true) || ! $uses($key->columns)) {
                continue;
            }

            foreach ($desired->foreignKeys as $kept) {
                if ($kept->originalName === $key->name && ! in_array($kept, $changes->addedForeignKeys, true)) {
                    $droppedKeys[] = $key;
                    $addedKeys[] = $kept;
                }
            }
        }

        $primaryKey = $changes->primaryKey;

        if ($primaryKey === null && $uses($current->primaryKey)) {
            $primaryKey = ['from' => $current->primaryKey, 'to' => $desired->primaryKey];
        }

        $statements = [];

        foreach ($droppedKeys as $key) {
            $statements[] = $alter('DROP CONSTRAINT '.($this->quote)($key->name));
        }

        foreach ($droppedIndexes as $index) {
            $statements[] = $index->constraint
                ? $alter('DROP CONSTRAINT '.($this->quote)($index->name))
                : sprintf('DROP INDEX %s ON %s', ($this->quote)($index->name), $table);
        }

        if ($primaryKey !== null && $primaryKey['from'] !== []) {
            $statements[] = $alter('DROP CONSTRAINT '.($this->quote)($current->primaryKeyName ?? 'PK_'.$current->table->name));
        }

        // Default constraints of dropped columns, of columns changing type and of changed defaults.
        $newDefaults = [];

        foreach ($changes->droppedColumns as $column) {
            if (isset($defaults[$column->name])) {
                $statements[] = $alter('DROP CONSTRAINT '.($this->quote)($defaults[$column->name]));
            }
        }

        foreach ($changes->changedColumns as ['from' => $from, 'to' => $to]) {
            $typeChanged = $this->normalizeType($from->type) !== $this->normalizeType($to->type);

            if (! $typeChanged && $from->default == $to->default) {
                continue;
            }

            if (isset($defaults[(string) $from->originalName])) {
                $statements[] = $alter('DROP CONSTRAINT '.($this->quote)($defaults[(string) $from->originalName]));
            }

            $newDefaults[] = $to;
        }

        foreach ($changes->droppedColumns as $column) {
            $statements[] = $alter('DROP COLUMN '.($this->quote)($column->name));
        }

        foreach ($changes->columnRenames as $from => $to) {
            $statements[] = $this->rename($table.'.'.($this->quote)($from), $to, 'COLUMN');
        }

        foreach ($changes->changedColumns as ['from' => $from, 'to' => $to]) {
            if (! in_array((string) $from->originalName, $rebuilt, true)) {
                continue;
            }

            $statements[] = $alter(sprintf('ALTER COLUMN %s %s%s %s', ($this->quote)($to->name), trim($to->type), $this->collation($to), $to->nullable ? 'NULL' : 'NOT NULL'));

            if ($this->normalizeType($from->type) !== $this->normalizeType($to->type)) {
                $warnings[] = new SchemaWarning('type_conversion', sprintf('Existing values of “%s” are converted to %s; if any row fails, nothing is changed.', $to->name, trim($to->type)), false);
            }
        }

        foreach ($changes->addedColumns as $column) {
            $statements[] = $alter('ADD '.$this->columnSql($column, $tableName));
        }

        foreach ($newDefaults as $column) {
            $value = $this->defaultSql($column->name, $column->default);

            if ($value !== null) {
                $statements[] = $alter(sprintf('ADD CONSTRAINT %s DEFAULT %s FOR %s', ($this->quote)($this->defaultName($tableName, $column->name)), $value, ($this->quote)($column->name)));
            }
        }

        if ($primaryKey !== null && $primaryKey['to'] !== []) {
            $statements[] = $alter('ADD '.$this->primaryKeySql($desired, $tableName));
        }

        foreach ($addedIndexes as $index) {
            $statements[] = $this->addIndexSql($table, $index);
        }

        foreach ($renamedIndexes as ['from' => $from, 'to' => $to]) {
            $statements[] = $from->constraint
                ? $this->rename($this->qualified($schema, $from->name), $to->name, 'OBJECT')
                : $this->rename($table.'.'.($this->quote)($from->name), $to->name, 'INDEX');
        }

        foreach ($addedKeys as $key) {
            $statements[] = $alter('ADD '.$this->foreignKeySql($key, $schema));
        }

        foreach ($changes->changedColumns as ['from' => $from, 'to' => $to]) {
            if ($from->comment !== $to->comment) {
                $statements[] = $this->description($schema, $current->table->name, $to->name, $from->comment, $to->comment);
            }
        }

        foreach ($changes->addedColumns as $column) {
            if ($column->comment !== null && $column->comment !== '') {
                $statements[] = $this->description($schema, $current->table->name, $column->name, null, $column->comment);
            }
        }

        if ($changes->options !== null && $changes->options['from']->comment !== $changes->options['to']->comment) {
            $statements[] = $this->description($schema, $current->table->name, null, $changes->options['from']->comment, $changes->options['to']->comment);
        }

        if ($changes->renameTableTo !== null) {
            $statements[] = $this->rename($table, $changes->renameTableTo, 'OBJECT');
        }

        return $statements;
    }

    /**
     * @return list<string>
     *
     * @throws SchemaChangeRejectedException
     */
    private function createTable(TableDefinition $desired): array
    {
        $schema = $desired->table->schema;
        $name = $desired->table->name;
        $table = $this->qualified($schema, $name);
        $lines = array_map(fn (ColumnDefinition $column): string => $this->columnSql($column, $name), $desired->columns);
        $after = [];

        if ($desired->primaryKey !== []) {
            $lines[] = $this->primaryKeySql($desired, $name);
        }

        foreach ($desired->indexes as $index) {
            if ($index->unique()) {
                $lines[] = sprintf('CONSTRAINT %s UNIQUE%s %s', ($this->quote)($index->name), $this->method($index), $this->columnList($index->columns));
            } else {
                $after[] = $this->addIndexSql($table, $index);
            }
        }

        foreach ($desired->foreignKeys as $key) {
            $lines[] = $this->foreignKeySql($key, $schema);
        }

        $statements = [sprintf("CREATE TABLE %s (\n  %s\n)", $table, implode(",\n  ", $lines)), ...$after];

        if ($desired->options->comment !== null && $desired->options->comment !== '') {
            $statements[] = $this->description($schema, $name, null, null, $desired->options->comment);
        }

        foreach ($desired->columns as $column) {
            if ($column->comment !== null && $column->comment !== '') {
                $statements[] = $this->description($schema, $name, $column->name, null, $column->comment);
            }
        }

        return $statements;
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    private function columnSql(ColumnDefinition $column, string $table): string
    {
        if ($column->generationExpression !== null && $column->generationExpression !== '') {
            // Read from the database (a locked computed column): kept as written.
            return ($this->quote)($column->name).' AS '.$column->generationExpression;
        }

        $sql = ($this->quote)($column->name).' '.trim($column->type).$this->collation($column);
        $sql .= $column->nullable ? ' NULL' : ' NOT NULL';

        if ($column->autoIncrement) {
            $sql .= ' IDENTITY(1,1)';
        }

        $default = $this->defaultSql($column->name, $column->default);

        if ($default !== null) {
            $sql .= sprintf(' CONSTRAINT %s DEFAULT %s', ($this->quote)($this->defaultName($table, $column->name)), $default);
        }

        return $sql;
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    private function collation(ColumnDefinition $column): string
    {
        return $column->collation === null || $column->collation === '' ? '' : ' COLLATE '.$this->token($column->collation, 'collation');
    }

    private function defaultName(string $table, string $column): string
    {
        return mb_substr('DF_'.$table.'_'.$column, 0, $this->maxIdentifierLength());
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    private function primaryKeySql(TableDefinition $desired, string $table): string
    {
        $name = $desired->primaryKeyName === null || $desired->primaryKeyName === '' ? mb_substr('PK_'.$table, 0, $this->maxIdentifierLength()) : $desired->primaryKeyName;

        return sprintf('CONSTRAINT %s PRIMARY KEY %s', ($this->quote)($name), $this->columnList($desired->primaryKey));
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    private function addIndexSql(string $table, IndexDefinition $index): string
    {
        if ($index->unique() && $index->constraint) {
            return sprintf('ALTER TABLE %s ADD CONSTRAINT %s UNIQUE%s %s', $table, ($this->quote)($index->name), $this->method($index), $this->columnList($index->columns));
        }

        return sprintf(
            'CREATE %sINDEX %s ON %s %s',
            ($index->unique() ? 'UNIQUE ' : '').ltrim($this->method($index).' '),
            ($this->quote)($index->name),
            $table,
            $this->columnList($index->columns),
        );
    }

    /**
     * " CLUSTERED" / " NONCLUSTERED", or '' for the server's choice.
     *
     * @throws SchemaChangeRejectedException
     */
    private function method(IndexDefinition $index): string
    {
        if ($index->method === null || $index->method === '') {
            return '';
        }

        $method = strtoupper($index->method);

        if (! in_array($method, self::INDEX_METHODS, true)) {
            throw new SchemaChangeRejectedException(sprintf('Index “%s”: “%s” is not a supported index kind.', $index->name, $index->method), 'invalid_definition');
        }

        return ' '.$method;
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    private function foreignKeySql(ForeignKeyDefinition $key, ?string $schema): string
    {
        return sprintf(
            'CONSTRAINT %s FOREIGN KEY %s REFERENCES %s %s%s%s',
            ($this->quote)($key->name),
            $this->columnList($key->columns),
            $this->qualified($key->referencedSchema ?? $schema, $key->referencedTable),
            $this->columnList($key->referencedColumns),
            $this->referentialAction('ON DELETE', $key->onDelete),
            $this->referentialAction('ON UPDATE', $key->onUpdate),
        );
    }

    /**
     * EXEC sp_rename: the object by its quoted name, the new name as written.
     */
    private function rename(string $quotedObject, string $newName, string $kind): string
    {
        return sprintf('EXEC sp_rename %s, %s, %s', ($this->literal)($quotedObject), ($this->literal)($newName), ($this->literal)($kind));
    }

    /**
     * Add, change or drop the MS_Description of the table (column null) or a column.
     */
    private function description(?string $schema, string $table, ?string $column, ?string $from, ?string $to): string
    {
        $from = $from === '' ? null : $from;
        $to = $to === '' ? null : $to;
        $target = [($this->literal)('SCHEMA'), ($this->literal)($schema ?? 'dbo'), ($this->literal)('TABLE'), ($this->literal)($table)];

        if ($column !== null) {
            array_push($target, ($this->literal)('COLUMN'), ($this->literal)($column));
        }

        $name = ($this->literal)('MS_Description');

        return match (true) {
            $to === null => sprintf('EXEC sp_dropextendedproperty %s, %s', $name, implode(', ', $target)),
            $from === null => sprintf('EXEC sp_addextendedproperty %s, %s, %s', $name, ($this->literal)($to), implode(', ', $target)),
            default => sprintf('EXEC sp_updateextendedproperty %s, %s, %s', $name, ($this->literal)($to), implode(', ', $target)),
        };
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    private function assertOptions(TableDefinition $desired): void
    {
        foreach ([$desired->options->engine, $desired->options->charset, $desired->options->collation] as $option) {
            if ($option !== null && $option !== '') {
                throw new SchemaChangeRejectedException('Storage engine, charset and table collation are MySQL options.', 'invalid_definition');
            }
        }
    }

    private function qualified(?string $schema, string $name): string
    {
        return ($schema === null || $schema === '' ? '' : ($this->quote)($schema).'.').($this->quote)($name);
    }
}
