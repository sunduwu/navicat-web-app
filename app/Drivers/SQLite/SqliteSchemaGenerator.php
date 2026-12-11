<?php

declare(strict_types=1);

namespace App\Drivers\SQLite;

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
 * DDL for the SQLite table designer.
 *
 * SQLite's ALTER TABLE can rename the table, rename a column (3.25+), add a column and
 * drop a column (3.35+); indexes are created and dropped on their own. Anything else is
 * the table rebuild from the SQLite documentation, in one transaction: create the new
 * table, copy the shared columns, drop the old one, rename the new one, recreate the
 * indexes and triggers, check the foreign keys.
 *
 * A rebuild is refused when the live CREATE TABLE holds what the designer cannot
 * represent (CHECK constraints, generated columns, WITHOUT ROWID): it would be lost.
 */
final class SqliteSchemaGenerator extends SchemaGenerator
{
    private const TEMPORARY_PREFIX = '__dbstudio_new_';

    /** Statements the driver runs outside the transaction (SQLite ignores them inside). */
    private const OUTSIDE_TRANSACTION = [
        'PRAGMA foreign_keys=OFF',
        'PRAGMA legacy_alter_table=ON',
        'PRAGMA legacy_alter_table=OFF',
        'PRAGMA foreign_keys=ON',
    ];

    /**
     * @param  Closure(string): string  $quote
     * @param  Closure(string): string  $literal
     * @param  string  $sqliteVersion  e.g. "3.45.1".
     */
    public function __construct(
        Closure $quote,
        Closure $literal,
        private readonly string $sqliteVersion,
    ) {
        parent::__construct($quote, $literal);
    }

    public static function runsOutsideTransaction(string $statement): bool
    {
        return in_array($statement, self::OUTSIDE_TRANSACTION, true);
    }

    public function types(): array
    {
        return ['INTEGER', 'TEXT', 'REAL', 'NUMERIC', 'BLOB', 'VARCHAR(255)', 'BOOLEAN', 'DATE', 'DATETIME', 'DECIMAL(10,2)'];
    }

    public function defaultExpressions(): array
    {
        return ['CURRENT_TIMESTAMP', 'CURRENT_DATE', 'CURRENT_TIME', 'NULL', 'TRUE', 'FALSE'];
    }

    /**
     * @return list<string>
     */
    public function referentialActions(): array
    {
        return ['NO ACTION', 'RESTRICT', 'CASCADE', 'SET NULL', 'SET DEFAULT'];
    }

    /**
     * @param  list<string>  $triggerSql  CREATE TRIGGER statements of the table (recreated after a rebuild).
     * @param  list<ReferencingForeignKey>  $referencing  Foreign keys of other tables that reference this one.
     *
     * @throws SchemaChangeRejectedException
     */
    public function plan(?TableDefinition $current, TableDefinition $desired, array $triggerSql = [], array $referencing = []): SchemaChangePlan
    {
        $changes = $this->changes($current, $desired);
        $this->assertSupported($changes);

        if ($changes->create) {
            return new SchemaChangePlan($this->createTable($desired, $desired->table->name), [], true);
        }

        if ($changes->isEmpty()) {
            return new SchemaChangePlan([], [], true);
        }

        $warnings = $this->warnings($changes);

        if (! $this->needsRebuild($changes)) {
            return new SchemaChangePlan($this->alterStatements($changes), $warnings, true);
        }

        $warnings[] = new SchemaWarning('rebuild', 'The table will be recreated and its rows copied into it.', false);

        $this->assertReferencesSurviveRebuild($changes, $referencing);

        return new SchemaChangePlan($this->rebuildStatements($changes, $triggerSql), $warnings, true, true);
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    public function action(TableReference $table, TableAction $action, ?string $newName, bool $cascade): SchemaChangePlan
    {
        $qualified = $this->qualified($table->database, $table->name);

        return match ($action) {
            TableAction::Rename => new SchemaChangePlan([sprintf('ALTER TABLE %s RENAME TO %s', $qualified, ($this->quote)($this->newTableName((string) $newName, $table->name)))], [], true),
            TableAction::Truncate => $cascade
                ? throw new SchemaChangeRejectedException('SQLite cannot truncate with cascade.', 'unsupported_change')
                : new SchemaChangePlan([sprintf('DELETE FROM %s', $qualified)], [new SchemaWarning('truncate', 'Every row of the table will be deleted.', true)], true),
            TableAction::Drop => new SchemaChangePlan([sprintf('DROP TABLE %s', $qualified)], [new SchemaWarning('drop_table', 'The table and all its data will be dropped.', true)], true),
        };
    }

    protected function typePattern(): string
    {
        return '/^[A-Za-z][A-Za-z0-9_ ]*(?:\(\s*\d+\s*(?:,\s*\d+\s*)?\))?$/';
    }

    protected function maxIdentifierLength(): int
    {
        return 128;
    }

    protected function normalizeExpression(string $expression): ?string
    {
        $upper = strtoupper($expression);

        return in_array($upper, ['CURRENT_TIMESTAMP', 'CURRENT_DATE', 'CURRENT_TIME'], true) ? $upper : $this->commonExpression($expression);
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    private function assertSupported(TableChanges $changes): void
    {
        $desired = $changes->desired;
        $options = $desired->options;

        if (array_filter([$options->comment, $options->engine, $options->charset, $options->collation], static fn (?string $value): bool => $value !== null && $value !== '') !== []) {
            throw new SchemaChangeRejectedException('SQLite tables have no comment, storage engine or charset.', 'invalid_definition');
        }

        foreach ($desired->columns as $column) {
            if (($column->comment ?? '') !== '' || ($column->charset ?? '') !== '' || ($column->onUpdate ?? '') !== '') {
                throw new SchemaChangeRejectedException(sprintf('Column “%s”: SQLite columns have no comment, charset or ON UPDATE.', $column->name), 'invalid_definition');
            }

            if ($column->autoIncrement && ($desired->primaryKey !== [$column->name] || strtoupper(trim($column->type)) !== 'INTEGER')) {
                throw new SchemaChangeRejectedException(sprintf('Column “%s”: SQLite auto-increment needs a single INTEGER PRIMARY KEY column.', $column->name), 'unsupported_change');
            }
        }
    }

    private function needsRebuild(TableChanges $changes): bool
    {
        if ($changes->orderChanged || $changes->primaryKey !== null || $changes->addedForeignKeys !== [] || $changes->droppedForeignKeys !== [] || $changes->options !== null) {
            return true;
        }

        foreach ($changes->changedColumns as ['from' => $from, 'to' => $to]) {
            // Only a rename can be done in place (3.25+).
            if ($from->spec() !== $to->spec() || ! $this->versionAtLeast('3.25.0')) {
                return true;
            }
        }

        foreach ($changes->addedColumns as $column) {
            if (! $this->canAddColumn($column)) {
                return true;
            }
        }

        $current = $changes->current;

        foreach ($changes->droppedColumns as $column) {
            if (! $this->versionAtLeast('3.35.0') || $current === null || in_array($column->name, $current->primaryKey, true)) {
                return true;
            }

            foreach ($current->indexes as $index) {
                if (in_array($column->name, $index->columns, true) || $index->locked()) {
                    return true;
                }
            }

            foreach ($current->foreignKeys as $key) {
                if (in_array($column->name, $key->columns, true)) {
                    return true;
                }
            }
        }

        foreach ($changes->droppedIndexes as $index) {
            // Indexes of UNIQUE/PRIMARY KEY constraints belong to the table definition.
            if ($index->constraint) {
                return true;
            }
        }

        foreach ($changes->addedIndexes as $index) {
            if ($index->constraint) {
                return true;
            }
        }

        foreach ($changes->renamedIndexes as ['from' => $from]) {
            if ($from->constraint) {
                return true;
            }
        }

        return false;
    }

    /**
     * ADD COLUMN takes neither PRIMARY KEY/UNIQUE nor a non-constant default, and a NOT
     * NULL column needs a default.
     */
    private function canAddColumn(ColumnDefinition $column): bool
    {
        if ($column->autoIncrement) {
            return false;
        }

        if ($column->default->kind === DefaultKind::Expression && str_starts_with(strtoupper(trim((string) $column->default->value)), 'CURRENT_')) {
            return false;
        }

        return $column->nullable || $column->default->kind !== DefaultKind::None;
    }

    /**
     * @return list<string>
     *
     * @throws SchemaChangeRejectedException
     */
    private function alterStatements(TableChanges $changes): array
    {
        $current = $changes->current ?? throw new SchemaChangeRejectedException('Nothing to alter.', 'invalid_definition');
        $database = $current->table->database;
        $table = $this->qualified($database, $current->table->name);
        $statements = [];
        $dropped = $changes->droppedIndexes;
        $added = $changes->addedIndexes;

        // SQLite has no ALTER INDEX … RENAME.
        foreach ($changes->renamedIndexes as ['from' => $from, 'to' => $to]) {
            $dropped[] = $from;
            $added[] = $to;
        }

        foreach ($dropped as $index) {
            $statements[] = 'DROP INDEX '.$this->qualified($database, $index->name);
        }

        foreach ($changes->droppedColumns as $column) {
            $statements[] = sprintf('ALTER TABLE %s DROP COLUMN %s', $table, ($this->quote)($column->name));
        }

        foreach ($changes->columnRenames as $from => $to) {
            $statements[] = sprintf('ALTER TABLE %s RENAME COLUMN %s TO %s', $table, ($this->quote)($from), ($this->quote)($to));
        }

        foreach ($changes->addedColumns as $column) {
            $statements[] = sprintf('ALTER TABLE %s ADD COLUMN %s', $table, $this->columnSql($column, false));
        }

        foreach ($added as $index) {
            $statements[] = $this->createIndex($database, $current->table->name, $index);
        }

        if ($changes->renameTableTo !== null) {
            $statements[] = sprintf('ALTER TABLE %s RENAME TO %s', $table, ($this->quote)($changes->renameTableTo));
        }

        return $statements;
    }

    /**
     * The rebuild runs with legacy_alter_table=ON, so SQLite does not rewrite the
     * references of other tables: renaming the table or a referenced column (or dropping
     * one) would leave their foreign keys pointing at names that no longer exist.
     *
     * @param  list<ReferencingForeignKey>  $referencing
     *
     * @throws SchemaChangeRejectedException
     */
    private function assertReferencesSurviveRebuild(TableChanges $changes, array $referencing): void
    {
        $current = $changes->current;

        if ($current === null) {
            return;
        }

        $dropped = array_map(static fn (ColumnDefinition $column): string => $column->name, $changes->droppedColumns);
        $broken = [];

        foreach ($referencing as $key) {
            if ($key->source->name === $current->table->name) {
                continue; // Its own keys are restated by the rebuild.
            }

            $columns = $key->referencedColumns !== [] ? $key->referencedColumns : $current->primaryKey;
            $touched = array_filter($columns, static fn (string $column): bool => in_array($column, $dropped, true) || $changes->newName($column) !== $column);

            if ($changes->renameTableTo !== null || $touched !== []) {
                $broken[] = $key->displayName();
            }
        }

        if ($broken !== []) {
            throw new SchemaChangeRejectedException(sprintf(
                'This change needs SQLite to recreate the table, which would break the foreign keys that reference it (%s). Rename the table or the referenced columns in a separate save, without other changes.',
                implode(', ', $broken),
            ), 'rebuild_refused');
        }
    }

    /**
     * @param  list<string>  $triggerSql
     * @return list<string>
     *
     * @throws SchemaChangeRejectedException
     */
    private function rebuildStatements(TableChanges $changes, array $triggerSql): array
    {
        $current = $changes->current ?? throw new SchemaChangeRejectedException('Nothing to alter.', 'invalid_definition');
        $desired = $changes->desired;
        $this->assertRebuildable($changes, $current, $triggerSql);

        $database = $current->table->database;
        $temporary = self::TEMPORARY_PREFIX.$current->table->name;
        $final = $desired->table->name;
        $kept = array_values(array_filter($desired->columns, static fn (ColumnDefinition $column): bool => ! $column->isNew()));

        $statements = [
            'PRAGMA foreign_keys=OFF',
            'PRAGMA legacy_alter_table=ON',
            ...array_slice($this->createTable($desired, $temporary, false), 0, 1),
        ];

        if ($kept !== []) {
            $statements[] = sprintf(
                'INSERT INTO %s %s SELECT %s FROM %s',
                $this->qualified($database, $temporary),
                $this->columnList(array_map(static fn (ColumnDefinition $column): string => $column->name, $kept)),
                implode(', ', array_map(fn (ColumnDefinition $column): string => ($this->quote)((string) $column->originalName), $kept)),
                $this->qualified($database, $current->table->name),
            );
        }

        $statements[] = 'DROP TABLE '.$this->qualified($database, $current->table->name);
        $statements[] = sprintf('ALTER TABLE %s RENAME TO %s', $this->qualified($database, $temporary), ($this->quote)($final));

        foreach ($desired->indexes as $index) {
            if ($index->constraint) {
                continue;
            }

            $live = $this->liveIndex($current, $index);
            $statements[] = $live !== null && $live->locked() ? (string) $live->definition : $this->createIndex($database, $final, $index);
        }

        array_push($statements, ...$triggerSql);
        $statements[] = sprintf('PRAGMA %s.foreign_key_check(%s)', ($this->quote)((string) $database), ($this->quote)($final));
        $statements[] = 'PRAGMA legacy_alter_table=OFF';
        $statements[] = 'PRAGMA foreign_keys=ON';

        return $statements;
    }

    /**
     * @param  list<string>  $triggerSql
     *
     * @throws SchemaChangeRejectedException
     */
    private function assertRebuildable(TableChanges $changes, TableDefinition $current, array $triggerSql): void
    {
        $found = [];
        $sql = $this->withoutQuotedText((string) $current->originalSql);

        if (preg_match('/\bCHECK\b/i', $sql) === 1 || $current->checkConstraints !== []) {
            $found[] = 'CHECK constraints';
        }

        if (preg_match('/\bGENERATED\b|\bAS\s*\(/i', $sql) === 1) {
            $found[] = 'generated columns';
        }

        if (preg_match('/\bWITHOUT\s+ROWID\b/i', $sql) === 1) {
            $found[] = 'WITHOUT ROWID';
        }

        // Not read into the model, so a rebuild would drop them.
        if (preg_match('/\bCOLLATE\b/i', $sql) === 1) {
            $found[] = 'column collations';
        }

        if (preg_match('/\bON\s+CONFLICT\b|\bDEFERRABLE\b/i', $sql) === 1) {
            $found[] = 'conflict or deferral clauses';
        }

        if ($current->originalSql === null || $current->originalSql === '') {
            $found[] = 'an unreadable table definition';
        }

        if ($found !== []) {
            throw new SchemaChangeRejectedException(sprintf(
                'This change needs SQLite to recreate the table, which would lose its %s. Make the change with SQL instead.',
                implode(', ', $found),
            ), 'rebuild_refused');
        }

        $renames = $changes->renameTableTo !== null || $changes->columnRenames !== [] || $changes->droppedColumns !== [];

        if ($renames && $triggerSql !== []) {
            throw new SchemaChangeRejectedException('The table has triggers, which may refer to the renamed or dropped names: drop the triggers, change the table, then recreate them.', 'rebuild_refused');
        }

        foreach ($current->indexes as $index) {
            if ($index->locked() && $renames && $this->liveIndexKept($changes->desired, $index)) {
                throw new SchemaChangeRejectedException(sprintf('Index “%s” (%s) cannot be recreated after renaming or dropping names: drop it first.', $index->name, $index->lockReason), 'rebuild_refused');
            }
        }
    }

    /**
     * Quoted names and string literals removed, so keywords inside them do not count.
     */
    private function withoutQuotedText(string $sql): string
    {
        return (string) preg_replace('/"(?:[^"]|"")*"|\'(?:[^\']|\'\')*\'|`(?:[^`]|``)*`|\[[^\]]*\]/', '""', $sql);
    }

    private function liveIndex(TableDefinition $current, IndexDefinition $index): ?IndexDefinition
    {
        foreach ($current->indexes as $live) {
            if ($index->originalName !== null && $live->name === $index->originalName) {
                return $live;
            }
        }

        return null;
    }

    private function liveIndexKept(TableDefinition $desired, IndexDefinition $live): bool
    {
        foreach ($desired->indexes as $index) {
            if ($index->originalName === $live->name) {
                return true;
            }
        }

        return false;
    }

    /**
     * CREATE TABLE, then CREATE INDEX for the indexes that are not table constraints.
     *
     * @return list<string>
     *
     * @throws SchemaChangeRejectedException
     */
    private function createTable(TableDefinition $desired, string $name, bool $withIndexes = true): array
    {
        $inlinePrimaryKey = $this->inlinePrimaryKey($desired);
        $lines = array_map(fn (ColumnDefinition $column): string => $this->columnSql($column, $column->name === $inlinePrimaryKey), $desired->columns);

        if ($desired->primaryKey !== [] && $inlinePrimaryKey === null) {
            $lines[] = 'PRIMARY KEY '.$this->columnList($desired->primaryKey);
        }

        foreach ($desired->indexes as $index) {
            if ($index->constraint) {
                $lines[] = sprintf('CONSTRAINT %s UNIQUE %s', ($this->quote)($index->name), $this->columnList($index->columns));
            }
        }

        foreach ($desired->foreignKeys as $key) {
            $lines[] = $this->foreignKeySql($key);
        }

        $statements = [sprintf("CREATE TABLE %s (\n  %s\n)", $this->qualified($desired->table->database, $name), implode(",\n  ", $lines))];

        if ($withIndexes) {
            foreach ($desired->indexes as $index) {
                if (! $index->constraint) {
                    $statements[] = $this->createIndex($desired->table->database, $name, $index);
                }
            }
        }

        return $statements;
    }

    /**
     * The auto-increment column, which must be declared INTEGER PRIMARY KEY AUTOINCREMENT.
     */
    private function inlinePrimaryKey(TableDefinition $desired): ?string
    {
        foreach ($desired->columns as $column) {
            if ($column->autoIncrement) {
                return $column->name;
            }
        }

        return null;
    }

    /**
     * @throws SchemaChangeRejectedException
     */
    private function columnSql(ColumnDefinition $column, bool $primaryKey): string
    {
        $sql = ($this->quote)($column->name).' '.trim($column->type);

        if ($column->collation !== null && $column->collation !== '') {
            $sql .= ' COLLATE '.$this->token($column->collation, 'collation');
        }

        $sql .= $column->nullable ? ' NULL' : ' NOT NULL';
        $sql .= $this->defaultClause($column);

        if ($primaryKey) {
            $sql .= ' PRIMARY KEY AUTOINCREMENT';
        }

        return $sql;
    }

    private function createIndex(?string $database, string $table, IndexDefinition $index): string
    {
        return sprintf(
            'CREATE %sINDEX %s ON %s %s',
            $index->unique() ? 'UNIQUE ' : '',
            $this->qualified($database, $index->name),
            ($this->quote)($table),
            $this->columnList($index->columns),
        );
    }

    /**
     * SQLite foreign keys name a table of the same database, unqualified.
     *
     * @throws SchemaChangeRejectedException
     */
    private function foreignKeySql(ForeignKeyDefinition $key): string
    {
        return sprintf(
            'CONSTRAINT %s FOREIGN KEY %s REFERENCES %s %s%s%s',
            ($this->quote)($key->name),
            $this->columnList($key->columns),
            ($this->quote)($key->referencedTable),
            $this->columnList($key->referencedColumns),
            $this->referentialAction('ON DELETE', $key->onDelete),
            $this->referentialAction('ON UPDATE', $key->onUpdate),
        );
    }

    private function qualified(?string $database, string $name): string
    {
        return ($database === null || $database === '' ? '' : ($this->quote)($database).'.').($this->quote)($name);
    }

    private function versionAtLeast(string $minimum): bool
    {
        return preg_match('/^(\d+\.\d+\.\d+)/', $this->sqliteVersion, $match) === 1 && version_compare($match[1], $minimum, '>=');
    }
}
