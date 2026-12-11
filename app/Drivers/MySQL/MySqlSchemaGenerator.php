<?php

declare(strict_types=1);

namespace App\Drivers\MySQL;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Schema\ColumnDefinition;
use App\Data\Database\Schema\ForeignKeyDefinition;
use App\Data\Database\Schema\IndexDefinition;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\SchemaWarning;
use App\Data\Database\Schema\TableDefinition;
use App\Data\Database\Schema\TableOptions;
use App\Enums\TableAction;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Services\Database\Schema\SchemaGenerator;
use App\Services\Database\Schema\TableChanges;
use Closure;

/**
 * DDL for the MySQL and MariaDB table designer.
 *
 * DDL is not transactional here (each statement commits), so every change to one table
 * goes into a single ALTER TABLE wherever the server allows: it then applies entirely or
 * not at all. Only a table rename (RENAME TABLE, last) and re-adding a foreign key under
 * the name it is dropped from need statements of their own; such plans are flagged as
 * not atomic.
 */
final class MySqlSchemaGenerator extends SchemaGenerator
{
    private const TYPE_PATTERN = '/^(?:[A-Za-z][A-Za-z0-9_ ]*(?:\(\s*\d+\s*(?:,\s*\d+\s*)?\))?(?:\s+unsigned)?(?:\s+zerofill)?'
        ."|(?:enum|set)\\s*\\(\\s*'(?:[^'\\\\]|'')*'(?:\\s*,\\s*'(?:[^'\\\\]|'')*')*\\s*\\))$/i";

    private const INDEX_KINDS = ['BTREE', 'HASH', 'FULLTEXT', 'SPATIAL'];

    /**
     * @param  Closure(string): string  $quote
     * @param  Closure(string): string  $literal
     */
    public function __construct(
        Closure $quote,
        Closure $literal,
        private readonly bool $isMariaDb,
        private readonly string $serverVersion,
    ) {
        parent::__construct($quote, $literal);
    }

    public function types(): array
    {
        return [
            'int', 'int unsigned', 'bigint', 'bigint unsigned', 'smallint', 'tinyint', 'tinyint(1)', 'mediumint',
            'decimal(10,2)', 'float', 'double', 'bit(1)',
            'varchar(255)', 'char(36)', 'text', 'mediumtext', 'longtext', "enum('a','b')",
            'date', 'datetime', 'timestamp', 'time', 'year',
            'json', 'blob', 'longblob', 'varbinary(255)', 'binary(16)',
        ];
    }

    public function defaultExpressions(): array
    {
        return ['CURRENT_TIMESTAMP', 'CURRENT_TIMESTAMP(3)', 'CURRENT_TIMESTAMP(6)', 'NULL', 'TRUE', 'FALSE'];
    }

    /**
     * @return list<string>
     */
    public function referentialActions(): array
    {
        // InnoDB rejects SET DEFAULT.
        return ['NO ACTION', 'RESTRICT', 'CASCADE', 'SET NULL'];
    }

    /**
     * @return list<string>
     */
    public function indexMethods(): array
    {
        return self::INDEX_KINDS;
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    public function plan(?TableDefinition $current, TableDefinition $desired): SchemaChangePlan
    {
        $desired = $this->withKeyColumnsNotNull($desired);
        $changes = $this->changes($current, $desired);

        if ($changes->create) {
            return new SchemaChangePlan([$this->createTable($desired)], [], true);
        }

        if ($changes->isEmpty()) {
            return new SchemaChangePlan([], [], true);
        }

        $table = $this->qualified($desired->table->database, $changes->current?->table->name ?? $desired->table->name);
        [$first, $clauses] = $this->alterClauses($changes);
        $statements = [];

        foreach ([$first, $clauses] as $group) {
            if ($group !== []) {
                $statements[] = count($group) === 1
                    ? sprintf('ALTER TABLE %s %s', $table, $group[0])
                    : sprintf("ALTER TABLE %s\n  %s", $table, implode(",\n  ", $group));
            }
        }

        if ($changes->renameTableTo !== null) {
            $statements[] = sprintf('RENAME TABLE %s TO %s', $table, $this->qualified($desired->table->database, $changes->renameTableTo));
        }

        $warnings = $this->warnings($changes);
        $atomic = count($statements) === 1;

        if (! $atomic) {
            $warnings[] = new SchemaWarning('non_atomic', sprintf('This change runs as %d statements and cannot be rolled back if one fails.', count($statements)), false);
        }

        return new SchemaChangePlan($statements, $warnings, $atomic);
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    public function action(TableReference $table, TableAction $action, ?string $newName, bool $cascade): SchemaChangePlan
    {
        $qualified = $this->qualified($table->database, $table->name);

        return match ($action) {
            TableAction::Rename => new SchemaChangePlan([sprintf('RENAME TABLE %s TO %s', $qualified, $this->qualified($table->database, $this->newTableName((string) $newName, $table->name)))], [], true),
            TableAction::Truncate => $cascade
                ? throw new SchemaChangeRejectedException('MySQL cannot truncate with cascade.', 'unsupported_change')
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
        return 64;
    }

    protected function normalizeExpression(string $expression): ?string
    {
        if (preg_match('/^(current_timestamp|now)(?:\(\s*(\d?)\s*\))?$/i', $expression, $match) === 1) {
            return isset($match[2]) && $match[2] !== '' ? sprintf('CURRENT_TIMESTAMP(%d)', $match[2]) : 'CURRENT_TIMESTAMP';
        }

        if (preg_match('/^current_date(\(\s*\))?$/i', $expression) === 1) {
            return 'CURRENT_DATE';
        }

        return $this->commonExpression($expression);
    }

    /**
     * Clauses of the ALTER statement(s): [those that must run first, the rest].
     *
     * @return array{list<string>, list<string>}
     *
     * @throws SchemaChangeRejectedException
     */
    private function alterClauses(TableChanges $changes): array
    {
        $current = $changes->current ?? throw new SchemaChangeRejectedException('Nothing to alter.', 'invalid_definition');
        $desired = $changes->desired;
        $first = [];
        $clauses = [];
        $readdedKeys = array_map(static fn (ForeignKeyDefinition $key): string => $key->name, $changes->addedForeignKeys);
        $renameIndexes = $this->supportsRenameIndex();
        $addedIndexes = $changes->addedIndexes;
        $droppedIndexes = $changes->droppedIndexes;

        if (! $renameIndexes) {
            foreach ($changes->renamedIndexes as ['from' => $from, 'to' => $to]) {
                $droppedIndexes[] = $from;
                $addedIndexes[] = $to;
            }
        }

        foreach ($changes->droppedForeignKeys as $key) {
            // The same name cannot be dropped and added in one ALTER.
            $clause = 'DROP FOREIGN KEY '.($this->quote)($key->name);

            if (in_array($key->name, $readdedKeys, true)) {
                $first[] = $clause;
            } else {
                $clauses[] = $clause;
            }
        }

        foreach ($droppedIndexes as $index) {
            $clauses[] = 'DROP INDEX '.($this->quote)($index->name);
        }

        if ($changes->primaryKey !== null && $changes->primaryKey['from'] !== []) {
            $clauses[] = 'DROP PRIMARY KEY';
        }

        foreach ($changes->droppedColumns as $column) {
            $clauses[] = 'DROP COLUMN '.($this->quote)($column->name);
        }

        array_push($clauses, ...$this->columnClauses($changes, $current, $desired));

        if ($changes->primaryKey !== null && $changes->primaryKey['to'] !== []) {
            $clauses[] = 'ADD PRIMARY KEY '.$this->columnList($changes->primaryKey['to']);
        }

        foreach ($addedIndexes as $index) {
            $clauses[] = 'ADD '.$this->indexSql($index);
        }

        if ($renameIndexes) {
            foreach ($changes->renamedIndexes as ['from' => $from, 'to' => $to]) {
                $clauses[] = sprintf('RENAME INDEX %s TO %s', ($this->quote)($from->name), ($this->quote)($to->name));
            }
        }

        foreach ($changes->addedForeignKeys as $key) {
            $clauses[] = 'ADD '.$this->foreignKeySql($key, $desired->table->database);
        }

        if ($changes->options !== null) {
            array_push($clauses, ...$this->optionClauses($changes->options['from'], $changes->options['to']));
        }

        if ($first !== [] && $clauses === []) {
            return [[], $first];
        }

        return [$first, $clauses];
    }

    /**
     * CHANGE and ADD COLUMN clauses. Without a reorder, changed columns stay in place and
     * new ones are appended; with one, every column is restated in its final position.
     *
     * @return list<string>
     *
     * @throws SchemaChangeRejectedException
     */
    private function columnClauses(TableChanges $changes, TableDefinition $current, TableDefinition $desired): array
    {
        $clauses = [];

        if (! $changes->orderChanged) {
            foreach ($changes->changedColumns as ['from' => $from, 'to' => $to]) {
                $clauses[] = sprintf('CHANGE COLUMN %s %s', ($this->quote)($from->name), $this->columnSql($to));
            }

            foreach ($changes->addedColumns as $column) {
                $clauses[] = 'ADD COLUMN '.$this->columnSql($column);
            }

            return $clauses;
        }

        foreach ($current->columns as $column) {
            if ($column->locked()) {
                throw new SchemaChangeRejectedException('Columns cannot be reordered while the table has generated columns.', 'unsupported_change');
            }
        }

        $previous = null;

        foreach ($desired->columns as $column) {
            $position = $previous === null ? ' FIRST' : ' AFTER '.($this->quote)($previous);
            $clauses[] = $column->isNew()
                ? 'ADD COLUMN '.$this->columnSql($column).$position
                : sprintf('CHANGE COLUMN %s %s%s', ($this->quote)((string) $column->originalName), $this->columnSql($column), $position);
            $previous = $column->name;
        }

        return $clauses;
    }

    /**
     * `name` type [CHARACTER SET] [COLLATE] [NOT] NULL [DEFAULT] [ON UPDATE] [AUTO_INCREMENT] [COMMENT]
     *
     * @throws SchemaChangeRejectedException
     */
    private function columnSql(ColumnDefinition $column): string
    {
        $sql = ($this->quote)($column->name).' '.trim($column->type);
        // Only text types take a charset and collation (a column changed to a number
        // keeps them in the model, but MySQL would refuse them).
        $textual = $this->typeFamily($column->type) === 'text';

        if ($textual && $column->charset !== null && $column->charset !== '') {
            $sql .= ' CHARACTER SET '.$this->token($column->charset, 'character set');
        }

        if ($textual && $column->collation !== null && $column->collation !== '') {
            $sql .= ' COLLATE '.$this->token($column->collation, 'collation');
        }

        $sql .= $column->nullable ? ' NULL' : ' NOT NULL';
        $sql .= $this->defaultClause($column);

        if ($column->onUpdate !== null && $column->onUpdate !== '') {
            $onUpdate = $this->normalizeExpression(trim($column->onUpdate));

            if ($onUpdate === null || ! str_starts_with($onUpdate, 'CURRENT_TIMESTAMP')) {
                throw new SchemaChangeRejectedException(sprintf('Column “%s”: ON UPDATE must be CURRENT_TIMESTAMP.', $column->name), 'invalid_definition');
            }

            $sql .= ' ON UPDATE '.$onUpdate;
        }

        if ($column->autoIncrement) {
            $sql .= ' AUTO_INCREMENT';
        }

        if ($column->comment !== null && $column->comment !== '') {
            $sql .= ' COMMENT '.($this->literal)($column->comment);
        }

        return $sql;
    }

    /**
     * `[UNIQUE|FULLTEXT|SPATIAL] INDEX name (cols) [USING method]`
     *
     * @throws SchemaChangeRejectedException
     */
    private function indexSql(IndexDefinition $index): string
    {
        $method = $index->method === null || $index->method === '' ? null : strtoupper($index->method);

        if ($method !== null && ! in_array($method, self::INDEX_KINDS, true)) {
            throw new SchemaChangeRejectedException(sprintf('Index “%s”: “%s” is not a supported index type.', $index->name, $index->method), 'invalid_definition');
        }

        $prefix = match (true) {
            $method === 'FULLTEXT', $method === 'SPATIAL' => $method.' ',
            $index->unique() => 'UNIQUE ',
            default => '',
        };
        $using = $method === 'BTREE' || $method === 'HASH' ? ' USING '.$method : '';

        return sprintf('%sINDEX %s %s%s', $prefix, ($this->quote)($index->name), $this->columnList($index->columns), $using);
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    private function foreignKeySql(ForeignKeyDefinition $key, ?string $database): string
    {
        return sprintf(
            'CONSTRAINT %s FOREIGN KEY %s REFERENCES %s %s%s%s',
            ($this->quote)($key->name),
            $this->columnList($key->columns),
            $this->qualified($database, $key->referencedTable),
            $this->columnList($key->referencedColumns),
            $this->referentialAction('ON DELETE', $key->onDelete),
            $this->referentialAction('ON UPDATE', $key->onUpdate),
        );
    }

    /**
     * @return list<string>
     *
     * @throws SchemaChangeRejectedException
     */
    private function optionClauses(TableOptions $from, TableOptions $to): array
    {
        $clauses = [];

        if ($to->engine !== $from->engine && $to->engine !== null && $to->engine !== '') {
            $clauses[] = 'ENGINE='.$this->token($to->engine, 'storage engine');
        }

        if ($to->charset !== $from->charset && $to->charset !== null && $to->charset !== '') {
            $clauses[] = 'DEFAULT CHARSET='.$this->token($to->charset, 'character set');
        }

        if ($to->collation !== $from->collation && $to->collation !== null && $to->collation !== '') {
            $clauses[] = 'COLLATE='.$this->token($to->collation, 'collation');
        }

        if ($to->comment !== $from->comment) {
            $clauses[] = 'COMMENT='.($this->literal)($to->comment ?? '');
        }

        return $clauses;
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    private function createTable(TableDefinition $desired): string
    {
        $lines = array_map($this->columnSql(...), $desired->columns);

        if ($desired->primaryKey !== []) {
            $lines[] = 'PRIMARY KEY '.$this->columnList($desired->primaryKey);
        }

        foreach ($desired->indexes as $index) {
            $lines[] = $this->indexSql($index);
        }

        foreach ($desired->foreignKeys as $key) {
            $lines[] = $this->foreignKeySql($key, $desired->table->database);
        }

        $options = $this->optionClauses(new TableOptions, $desired->options);

        return sprintf(
            "CREATE TABLE %s (\n  %s\n)%s",
            $this->qualified($desired->table->database, $desired->table->name),
            implode(",\n  ", $lines),
            $options === [] ? '' : ' '.implode(' ', $options),
        );
    }

    private function qualified(?string $database, string $table): string
    {
        return ($database === null || $database === '' ? '' : ($this->quote)($database).'.').($this->quote)($table);
    }

    /**
     * RENAME INDEX: MySQL 5.7+, MariaDB 10.5.2+.
     */
    private function supportsRenameIndex(): bool
    {
        if (preg_match('/^(\d+\.\d+\.\d+)/', $this->serverVersion, $match) !== 1) {
            return false;
        }

        return version_compare($match[1], $this->isMariaDb ? '10.5.2' : '5.7.0', '>=');
    }
}
