<?php

declare(strict_types=1);

namespace App\Drivers\PostgreSQL;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Schema\ColumnDefinition;
use App\Data\Database\Schema\ForeignKeyDefinition;
use App\Data\Database\Schema\IndexDefinition;
use App\Data\Database\Schema\ReferencingForeignKey;
use App\Data\Database\Schema\SchemaChangePlan;
use App\Data\Database\Schema\SchemaWarning;
use App\Data\Database\Schema\TableDefinition;
use App\Enums\DefaultKind;
use App\Enums\TableAction;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Services\Database\Schema\SchemaGenerator;
use App\Services\Database\Schema\TableChanges;
use Closure;

/**
 * DDL for the PostgreSQL table designer. DDL is transactional here: the driver runs
 * every statement of a plan in one transaction, so a plan applies entirely or not at all.
 *
 * - Type changes convert existing rows with USING "column"::type.
 * - Auto-increment is an identity column (PostgreSQL 10+); an existing serial column
 *   loses its default when auto-increment is turned off (the sequence is kept).
 * - New unique keys are UNIQUE constraints; existing ones are dropped as what they are
 *   (constraint or index). A key that a foreign key depends on is never dropped.
 */
class PostgreSqlSchemaGenerator extends SchemaGenerator
{
    private const TYPE_PATTERN = '/^[A-Za-z][A-Za-z0-9_ ]*(?:\(\s*\d+\s*(?:,\s*\d+\s*)?\))?(?:\s+with(?:out)?\s+time\s+zone)?(?:\[\])*$/i';

    private const INDEX_METHODS = ['btree', 'hash', 'gin', 'gist', 'brin', 'spgist'];

    /**
     * @param  Closure(string): string  $quote
     * @param  Closure(string): string  $literal
     * @param  int  $serverVersionNum  server_version_num, e.g. 160002.
     */
    public function __construct(
        Closure $quote,
        Closure $literal,
        private readonly int $serverVersionNum,
    ) {
        parent::__construct($quote, $literal);
    }

    public function types(): array
    {
        return [
            'integer', 'bigint', 'smallint', 'numeric(10,2)', 'real', 'double precision', 'boolean',
            'text', 'varchar(255)', 'char(1)', 'uuid',
            'date', 'timestamp', 'timestamp with time zone', 'time', 'interval',
            'json', 'jsonb', 'bytea', 'inet', 'text[]', 'integer[]',
        ];
    }

    public function defaultExpressions(): array
    {
        $expressions = ['now()', 'CURRENT_TIMESTAMP', 'CURRENT_DATE', 'NULL', 'TRUE', 'FALSE'];

        if ($this->serverVersionNum >= 130000) {
            $expressions[] = 'gen_random_uuid()';
        }

        return $expressions;
    }

    /**
     * @return list<string>
     */
    public function indexMethods(): array
    {
        return self::INDEX_METHODS;
    }

    public function supportsAutoIncrement(): bool
    {
        return $this->serverVersionNum >= 100000;
    }

    /**
     * @param  list<ReferencingForeignKey>  $referencing  Foreign keys of other tables that reference this one.
     *
     * @throws SchemaChangeRejectedException
     */
    public function plan(?TableDefinition $current, TableDefinition $desired, array $referencing = []): SchemaChangePlan
    {
        $desired = $this->withKeyColumnsNotNull($desired);
        $changes = $this->changes($current, $desired);
        $this->assertOptions($desired);

        if ($changes->create) {
            return new SchemaChangePlan($this->createTable($desired), [], $this->atomic());
        }

        if ($changes->isEmpty()) {
            return new SchemaChangePlan([], [], $this->atomic());
        }

        if ($changes->orderChanged) {
            throw new SchemaChangeRejectedException('PostgreSQL cannot reorder columns. New columns are added at the end.', 'unsupported_change');
        }

        $this->assertNotReferenced($changes, $referencing);

        $warnings = $this->warnings($changes);
        $statements = $this->alterStatements($changes, $warnings);
        $this->assertStatements($changes, $statements);

        return new SchemaChangePlan($statements, $warnings, $this->atomic());
    }

    /** Whether a plan applies entirely or not at all (DDL in one transaction). */
    protected function atomic(): bool
    {
        return true;
    }

    /**
     * Refuse a plan the engine cannot run as generated. PostgreSQL runs any.
     *
     * @param  list<string>  $statements
     *
     * @throws SchemaChangeRejectedException
     */
    protected function assertStatements(TableChanges $changes, array $statements): void {}

    /**
     * Statements that remove the old primary key, before columns change.
     *
     * @return list<string>
     *
     * @throws SchemaChangeRejectedException
     */
    protected function dropPrimaryKeyStatements(TableChanges $changes, string $table): array
    {
        if ($changes->primaryKey === null || $changes->primaryKey['from'] === []) {
            return [];
        }

        $current = $changes->current ?? throw new SchemaChangeRejectedException('Nothing to alter.', 'invalid_definition');

        return [sprintf('ALTER TABLE %s DROP CONSTRAINT %s', $table, ($this->quote)($current->primaryKeyName ?? $current->table->name.'_pkey'))];
    }

    /**
     * Statements that add the new primary key, after columns change.
     *
     * @param  list<SchemaWarning>  $warnings
     * @return list<string>
     */
    protected function addPrimaryKeyStatements(TableChanges $changes, string $table, array &$warnings): array
    {
        if ($changes->primaryKey === null || $changes->primaryKey['to'] === []) {
            return [];
        }

        return [sprintf('ALTER TABLE %s ADD %s', $table, $this->primaryKeySql($changes->desired))];
    }

    /**
     * Refuse an identity change the engine cannot make on an existing column.
     *
     * @throws SchemaChangeRejectedException
     */
    protected function assertIdentityChange(ColumnDefinition $from, ColumnDefinition $to): void
    {
        $this->assertIdentitySupported();
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    public function action(TableReference $table, TableAction $action, ?string $newName, bool $cascade): SchemaChangePlan
    {
        $qualified = $this->qualified($table->schema, $table->name);

        return match ($action) {
            TableAction::Rename => new SchemaChangePlan([sprintf('ALTER TABLE %s RENAME TO %s', $qualified, ($this->quote)($this->newTableName((string) $newName, $table->name)))], [], $this->atomic()),
            TableAction::Truncate => new SchemaChangePlan(
                [sprintf('TRUNCATE TABLE %s%s', $qualified, $cascade ? ' CASCADE' : '')],
                $cascade
                    ? [new SchemaWarning('truncate', 'Every row of the table, and of every table that references it, will be deleted.', true)]
                    : [new SchemaWarning('truncate', 'Every row of the table will be deleted.', true)],
                $this->atomic(),
            ),
            TableAction::Drop => new SchemaChangePlan([sprintf('DROP TABLE %s', $qualified)], [new SchemaWarning('drop_table', 'The table and all its data will be dropped.', true)], $this->atomic()),
        };
    }

    protected function typePattern(): string
    {
        return self::TYPE_PATTERN;
    }

    protected function maxIdentifierLength(): int
    {
        return 63;
    }

    protected function normalizeExpression(string $expression): ?string
    {
        $lower = strtolower((string) preg_replace('/\s+/', '', $expression));

        return match (true) {
            $lower === 'now()' => 'now()',
            $lower === 'current_timestamp' => 'CURRENT_TIMESTAMP',
            $lower === 'current_date' => 'CURRENT_DATE',
            $lower === 'gen_random_uuid()' && $this->serverVersionNum >= 130000 => 'gen_random_uuid()',
            default => $this->commonExpression($expression),
        };
    }

    /**
     * @param  list<SchemaWarning>  $warnings
     * @return list<string>
     *
     * @throws SchemaChangeRejectedException
     */
    private function alterStatements(TableChanges $changes, array &$warnings): array
    {
        $current = $changes->current ?? throw new SchemaChangeRejectedException('Nothing to alter.', 'invalid_definition');
        $schema = $current->table->schema;
        $table = $this->qualified($schema, $current->table->name);
        $alter = static fn (string $clause): string => sprintf('ALTER TABLE %s %s', $table, $clause);
        $statements = [];

        foreach ($changes->droppedForeignKeys as $key) {
            $statements[] = $alter('DROP CONSTRAINT '.($this->quote)($key->name));
        }

        foreach ($changes->droppedIndexes as $index) {
            $statements[] = $index->constraint
                ? $alter('DROP CONSTRAINT '.($this->quote)($index->name))
                : 'DROP INDEX '.$this->qualified($schema, $index->name);
        }

        array_push($statements, ...$this->dropPrimaryKeyStatements($changes, $table));

        foreach ($changes->droppedColumns as $column) {
            $statements[] = $alter('DROP COLUMN '.($this->quote)($column->name));
        }

        foreach ($changes->columnRenames as $from => $to) {
            $statements[] = $alter(sprintf('RENAME COLUMN %s TO %s', ($this->quote)($from), ($this->quote)($to)));
        }

        foreach ($changes->changedColumns as ['from' => $from, 'to' => $to]) {
            array_push($statements, ...$this->columnChanges($table, $from, $to, $warnings));
        }

        foreach ($changes->addedColumns as $column) {
            $statements[] = $alter('ADD COLUMN '.$this->columnSql($column));

            if ($column->comment !== null && $column->comment !== '') {
                $statements[] = $this->columnComment($table, $column->name, $column->comment);
            }
        }

        array_push($statements, ...$this->addPrimaryKeyStatements($changes, $table, $warnings));

        foreach ($changes->addedIndexes as $index) {
            $statements[] = $this->addIndexSql($table, $index);
        }

        foreach ($changes->renamedIndexes as ['from' => $from, 'to' => $to]) {
            $statements[] = $from->constraint
                ? $alter(sprintf('RENAME CONSTRAINT %s TO %s', ($this->quote)($from->name), ($this->quote)($to->name)))
                : sprintf('ALTER INDEX %s RENAME TO %s', $this->qualified($schema, $from->name), ($this->quote)($to->name));
        }

        foreach ($changes->addedForeignKeys as $key) {
            $statements[] = $alter('ADD '.$this->foreignKeySql($key, $schema));
        }

        if ($changes->options !== null && $changes->options['from']->comment !== $changes->options['to']->comment) {
            $statements[] = sprintf('COMMENT ON TABLE %s IS %s', $table, $this->commentLiteral($changes->options['to']->comment));
        }

        if ($changes->renameTableTo !== null) {
            $statements[] = $alter('RENAME TO '.($this->quote)($changes->renameTableTo));
        }

        return $statements;
    }

    /**
     * ALTER COLUMN statements for one changed column (already renamed).
     *
     * @param  list<SchemaWarning>  $warnings
     * @return list<string>
     *
     * @throws SchemaChangeRejectedException
     */
    private function columnChanges(string $table, ColumnDefinition $from, ColumnDefinition $to, array &$warnings): array
    {
        $column = ($this->quote)($to->name);
        $alter = static fn (string $clause): string => sprintf('ALTER TABLE %s ALTER COLUMN %s %s', $table, $column, $clause);
        $statements = [];

        if ($this->normalizeType($from->type) !== $this->normalizeType($to->type) || $from->collation !== $to->collation) {
            $type = trim($to->type);
            // An explicit cast is needed only across type families (text → integer).
            // Within a family it is avoided: ::varchar(10) would silently truncate,
            // while the implicit conversion fails and rolls the change back.
            $family = $this->typeFamily($from->type);
            $using = $this->normalizeType($from->type) !== $this->normalizeType($to->type)
                && ($family === 'other' || $family !== $this->typeFamily($to->type));
            $statements[] = $alter(sprintf('TYPE %s%s', $type, $this->collation($to)).($using ? sprintf(' USING %s::%s', $column, $type) : ''));

            if ($this->normalizeType($from->type) !== $this->normalizeType($to->type)) {
                $warnings[] = new SchemaWarning('type_conversion', sprintf('Existing values of “%s” are converted to %s; if any row fails, nothing is changed.', $to->name, $type), false);
            }
        }

        if ($from->nullable !== $to->nullable) {
            $statements[] = $alter($to->nullable ? 'DROP NOT NULL' : 'SET NOT NULL');
        }

        $isSerial = $from->autoIncrement && $from->default->kind === DefaultKind::Preserved && str_starts_with(strtolower((string) $from->default->value), 'nextval(');

        if ($from->autoIncrement && ! $to->autoIncrement && $isSerial) {
            $statements[] = $alter('DROP DEFAULT');
            $warnings[] = new SchemaWarning('sequence_kept', sprintf('“%s” no longer takes values from its sequence; the sequence itself is kept.', $to->name), false);
        } elseif ($from->default != $to->default) {
            $default = $this->defaultSql($to->name, $to->default);
            $statements[] = $alter($default === null ? 'DROP DEFAULT' : 'SET DEFAULT '.$default);
        }

        if ($from->autoIncrement !== $to->autoIncrement && ! $isSerial) {
            $this->assertIdentityChange($from, $to);
            $statements[] = $alter($to->autoIncrement ? 'ADD GENERATED BY DEFAULT AS IDENTITY' : 'DROP IDENTITY IF EXISTS');
        }

        if ($from->comment !== $to->comment) {
            $statements[] = $this->columnComment($table, $to->name, $to->comment);
        }

        return $statements;
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    private function columnSql(ColumnDefinition $column): string
    {
        $sql = ($this->quote)($column->name).' '.trim($column->type).$this->collation($column);
        $sql .= $column->nullable ? ' NULL' : ' NOT NULL';
        $sql .= $this->defaultClause($column);

        if ($column->autoIncrement) {
            $this->assertIdentitySupported();
            $sql .= ' GENERATED BY DEFAULT AS IDENTITY';
        }

        return $sql;
    }

    private function collation(ColumnDefinition $column): string
    {
        return $column->collation === null || $column->collation === '' ? '' : ' COLLATE '.($this->quote)($column->collation);
    }

    protected function primaryKeySql(TableDefinition $desired): string
    {
        $name = $desired->primaryKeyName === null || $desired->primaryKeyName === '' ? '' : 'CONSTRAINT '.($this->quote)($desired->primaryKeyName).' ';

        return $name.'PRIMARY KEY '.$this->columnList($desired->primaryKey);
    }

    /**
     * A new unique key is a constraint (unless it needs another method); a plain index
     * is CREATE INDEX.
     *
     * @throws SchemaChangeRejectedException
     */
    private function addIndexSql(string $table, IndexDefinition $index): string
    {
        $method = $this->method($index);

        if ($index->unique() && ($method === null || $method === 'btree')) {
            return sprintf('ALTER TABLE %s ADD CONSTRAINT %s UNIQUE %s', $table, ($this->quote)($index->name), $this->columnList($index->columns));
        }

        return sprintf(
            'CREATE %sINDEX %s ON %s%s %s',
            $index->unique() ? 'UNIQUE ' : '',
            ($this->quote)($index->name),
            $table,
            $method === null ? '' : ' USING '.$method,
            $this->columnList($index->columns),
        );
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    private function method(IndexDefinition $index): ?string
    {
        if ($index->method === null || $index->method === '') {
            return null;
        }

        $method = strtolower($index->method);

        if (! in_array($method, self::INDEX_METHODS, true)) {
            throw new SchemaChangeRejectedException(sprintf('Index “%s”: “%s” is not a supported index method.', $index->name, $index->method), 'invalid_definition');
        }

        return $method;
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
     * @return list<string>
     *
     * @throws SchemaChangeRejectedException
     */
    private function createTable(TableDefinition $desired): array
    {
        $schema = $desired->table->schema;
        $table = $this->qualified($schema, $desired->table->name);
        $lines = array_map($this->columnSql(...), $desired->columns);
        $after = [];

        if ($desired->primaryKey !== []) {
            $lines[] = $this->primaryKeySql($desired);
        }

        foreach ($desired->indexes as $index) {
            $method = $this->method($index);

            if ($index->unique() && ($method === null || $method === 'btree')) {
                $lines[] = sprintf('CONSTRAINT %s UNIQUE %s', ($this->quote)($index->name), $this->columnList($index->columns));
            } else {
                $after[] = $this->addIndexSql($table, $index);
            }
        }

        foreach ($desired->foreignKeys as $key) {
            $lines[] = $this->foreignKeySql($key, $schema);
        }

        $statements = [sprintf("CREATE TABLE %s (\n  %s\n)", $table, implode(",\n  ", $lines)), ...$after];

        if ($desired->options->comment !== null && $desired->options->comment !== '') {
            $statements[] = sprintf('COMMENT ON TABLE %s IS %s', $table, $this->commentLiteral($desired->options->comment));
        }

        foreach ($desired->columns as $column) {
            if ($column->comment !== null && $column->comment !== '') {
                $statements[] = $this->columnComment($table, $column->name, $column->comment);
            }
        }

        return $statements;
    }

    /**
     * Unique keys and the primary key that foreign keys of other tables depend on
     * cannot be dropped here (DROP CASCADE would silently drop those foreign keys).
     *
     * @param  list<ReferencingForeignKey>  $referencing
     *
     * @throws SchemaChangeRejectedException
     */
    private function assertNotReferenced(TableChanges $changes, array $referencing): void
    {
        if ($referencing === []) {
            return;
        }

        $dropped = array_map(static fn (IndexDefinition $index): array => $index->columns, array_filter($changes->droppedIndexes, static fn (IndexDefinition $index): bool => $index->unique()));

        if ($changes->primaryKey !== null && $changes->primaryKey['from'] !== []) {
            $dropped[] = $changes->primaryKey['from'];
        }

        foreach ($dropped as $columns) {
            foreach ($referencing as $key) {
                $referenced = $key->referencedColumns;
                sort($referenced);
                sort($columns);

                if ($referenced === $columns) {
                    throw new SchemaChangeRejectedException(sprintf(
                        'Foreign key %s depends on (%s). Drop or change that foreign key first.',
                        $key->displayName(),
                        implode(', ', $key->referencedColumns),
                    ), 'unsupported_change');
                }
            }
        }
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    private function assertOptions(TableDefinition $desired): void
    {
        foreach ([$desired->options->engine, $desired->options->charset, $desired->options->collation] as $option) {
            if ($option !== null && $option !== '') {
                throw new SchemaChangeRejectedException('Storage engine, charset and collation are MySQL options.', 'invalid_definition');
            }
        }
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    private function assertIdentitySupported(): void
    {
        if (! $this->supportsAutoIncrement()) {
            throw new SchemaChangeRejectedException('Auto-increment (identity) columns need PostgreSQL 10 or later.', 'unsupported_change');
        }
    }

    private function columnComment(string $table, string $column, ?string $comment): string
    {
        return sprintf('COMMENT ON COLUMN %s.%s IS %s', $table, ($this->quote)($column), $this->commentLiteral($comment));
    }

    private function commentLiteral(?string $comment): string
    {
        return $comment === null || $comment === '' ? 'NULL' : ($this->literal)($comment);
    }

    protected function qualified(?string $schema, string $name): string
    {
        return ($schema === null || $schema === '' ? '' : ($this->quote)($schema).'.').($this->quote)($name);
    }
}
