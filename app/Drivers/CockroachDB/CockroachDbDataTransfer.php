<?php

declare(strict_types=1);

namespace App\Drivers\CockroachDB;

use App\Data\Database\Import\ImportBatchResult;
use App\Data\Database\Import\ImportWrite;
use App\Data\Import\MissingValue;
use App\Enums\DuplicateAction;
use App\Exceptions\Database\QueryExecutionException;

/**
 * Where exports and imports differ from PostgreSQL, used by CockroachDbDriver.
 */
trait CockroachDbDataTransfer
{
    /** Whether the column list of the table being exported left out the hidden rowid. */
    private bool $exportLeftOutRowid = false;

    /**
     * A snapshot a moment in the past: a read at a fixed timestamp is never restarted
     * by a write that comes after it (SERIALIZABLE reads can be).
     */
    protected function snapshotBeginSql(): string
    {
        return "BEGIN TRANSACTION AS OF SYSTEM TIME '-1us'";
    }

    /**
     * In CREATE TABLE: a table created without a primary key gets a hidden rowid key,
     * and adding the real key afterwards would rewrite every row (ALTER PRIMARY KEY).
     */
    protected function primaryKeyInCreateTable(): bool
    {
        return true;
    }

    /** The key on the hidden rowid is CockroachDB's own: a new table gets it again. */
    protected function exportsConstraint(string $type, string $definition): bool
    {
        return ! ($type === 'p' && $this->exportLeftOutRowid && preg_match('/^PRIMARY KEY \(rowid( ASC)?\)$/', $definition) === 1);
    }

    /**
     * The columns, without the hidden rowid CockroachDB adds to a table without a
     * primary key: the restored table gets its own.
     */
    protected function exportedColumns(string $oid): array
    {
        $hidden = array_column($this->select(
            "SELECT ic.column_name AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             JOIN information_schema.columns ic ON ic.table_catalog = current_database() AND ic.table_schema = n.nspname AND ic.table_name = c.relname
             WHERE c.oid = ?::oid AND ic.is_hidden = 'YES'",
            [$oid],
        ), 'name');
        $columns = [];
        $this->exportLeftOutRowid = false;

        foreach (parent::exportedColumns($oid) as $column) {
            if ($column['name'] === 'rowid' && in_array('rowid', $hidden, true) && $column['expression'] === 'unique_rowid()') {
                $this->exportLeftOutRowid = true;

                continue;
            }

            $columns[] = $column;
        }

        return $columns;
    }

    /**
     * PostgreSQL tells inserted from updated rows by xmax, which CockroachDB does not
     * have: the rows whose key is already in the table are counted first, in the same
     * transaction.
     */
    protected function writeRows(ImportWrite $write, array $rows): ImportBatchResult
    {
        if ($write->duplicates !== DuplicateAction::Update) {
            return parent::writeRows($write, $rows);
        }

        $key = self::importKey($write);
        $positions = array_map(static fn (string $column): int => (int) array_search($column, $write->columns, true), $key);
        $tuples = [];
        $bindings = [];

        foreach ($rows as $row) {
            $values = array_map(static fn (int $position): mixed => $row[$position], $positions);
            $known = array_filter($values, static fn (mixed $value): bool => ! $value instanceof MissingValue);

            // A key that takes its default is not known before the insert: counted as new.
            if (count($known) === count($values)) {
                $tuples[] = '('.implode(', ', array_fill(0, count($known), '?')).')';
                array_push($bindings, ...array_values($known));
            }
        }

        $existing = $tuples === [] ? 0 : (int) ($this->runImportStatement(
            'SELECT count(*) FROM '.$this->qualifiedTableName($write->table->table)
            .' WHERE ('.$this->quotedImportColumns($key).') IN ('.implode(', ', $tuples).')',
            $bindings,
        )->fetchColumn() ?: 0);

        [$values, $valueBindings] = $this->importValues($rows);
        $updated = self::importUpdatedColumns($write);
        $sets = array_map(fn (string $column): string => $this->quoteIdentifier($column).' = EXCLUDED.'.$this->quoteIdentifier($column), $updated === [] ? [$key[0]] : $updated);
        $this->runImportStatement(
            'INSERT INTO '.$this->qualifiedTableName($write->table->table).' ('.$this->quotedImportColumns($write->columns).') VALUES '.$values
            .' ON CONFLICT ('.$this->quotedImportColumns($key).') DO UPDATE SET '.implode(', ', $sets),
            $valueBindings,
        );
        $count = count($rows);

        return new ImportBatchResult($count - $existing, $existing, 0);
    }

    public function insertRows(array $rows): ImportBatchResult
    {
        try {
            return parent::insertRows($rows);
        } catch (QueryExecutionException $exception) {
            throw self::retryRefusal($exception);
        }
    }

    public function commitImport(): void
    {
        try {
            parent::commitImport();
        } catch (QueryExecutionException $exception) {
            throw self::retryRefusal($exception);
        }
    }

    /**
     * CockroachDB asks a client to run a conflicting transaction again (40001). An import
     * is not retried: its rows were read from a file in batches that are gone by now.
     */
    private static function retryRefusal(QueryExecutionException $exception): QueryExecutionException
    {
        if ($exception->sqlState !== '40001') {
            return $exception;
        }

        return new QueryExecutionException(
            "CockroachDB asked to retry the import's transaction, so no row was kept: ".$exception->getMessage(),
            $exception->sqlState,
            $exception->engineCode,
            previous: $exception,
        );
    }
}
