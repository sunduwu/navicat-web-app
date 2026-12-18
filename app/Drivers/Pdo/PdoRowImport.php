<?php

declare(strict_types=1);

namespace App\Drivers\Pdo;

use App\Data\Database\Export\RawBytes;
use App\Data\Database\Import\ImportBatchResult;
use App\Data\Database\Import\ImportColumn;
use App\Data\Database\Import\ImportTable;
use App\Data\Database\Import\ImportWrite;
use App\Data\Database\Metadata\ColumnInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\QueryOptions;
use App\Data\Import\MissingValue;
use App\Enums\DuplicateAction;
use App\Enums\ImportValueKind;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\RowRejectedException;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * RowImportInterface for PDO drivers (AbstractPdoDriver). The engine prepares its session,
 * writes the rows and says which of its errors come from the data.
 */
trait PdoRowImport
{
    /** The import that is open, null when there is none. */
    private ?ImportWrite $import = null;

    private ?QueryOptions $importOptions = null;

    abstract protected function importValueKind(string $dataType): ImportValueKind;

    /**
     * Digits after the point of a decimal column, or of a second.
     */
    abstract protected function importScale(ColumnInfo $column, ImportValueKind $kind): ?int;

    /**
     * @throws DatabaseDriverException
     */
    abstract protected function importIsTransactional(TableReference $table): bool;

    /**
     * Prepare the session and open the transaction.
     *
     * @throws PDOException
     * @throws DatabaseDriverException
     */
    abstract protected function openImport(ImportWrite $write, QueryOptions $options): void;

    /**
     * Restore the session; the transaction is already over.
     *
     * @throws PDOException
     * @throws DatabaseDriverException
     */
    abstract protected function closeImport(QueryOptions $options): void;

    /**
     * @param  non-empty-list<list<string|int|bool|RawBytes|MissingValue|null>>  $rows
     *
     * @throws PDOException
     * @throws RowRejectedException
     * @throws DatabaseDriverException
     */
    abstract protected function writeRows(ImportWrite $write, array $rows): ImportBatchResult;

    /**
     * Whether the error was caused by the values of the rows, and not by the server, the
     * session or the statement.
     */
    abstract protected function isRowRejection(PDOException $exception): bool;

    /**
     * Work to do inside the transaction just before it is committed.
     *
     * @throws PDOException
     * @throws DatabaseDriverException
     */
    protected function beforeImportCommit(ImportWrite $write): void {}

    /**
     * @param  list<ColumnInfo>  $columns
     * @return list<string> The generated columns.
     *
     * @throws DatabaseDriverException
     */
    protected function importGeneratedColumns(TableReference $table, array $columns): array
    {
        return array_values(array_map(
            static fn (ColumnInfo $column): string => $column->name,
            array_filter($columns, static fn (ColumnInfo $column): bool => $column->generationExpression !== null),
        ));
    }

    /**
     * Unique indexes that are not keys (partial ones the catalogue does not mark).
     *
     * @return list<string>
     *
     * @throws DatabaseDriverException
     */
    protected function importExcludedIndexes(TableReference $table): array
    {
        return [];
    }

    /**
     * The most values one statement may bind.
     */
    protected function importParameterLimit(): int
    {
        return 65535;
    }

    /**
     * The code page a text column stores its values in, when it is not Unicode (SQL Server).
     *
     * @throws DatabaseDriverException
     */
    protected function importCodePage(ColumnInfo $column): ?string
    {
        return null;
    }

    /**
     * The statements that mark, undo and release a batch inside the import's transaction.
     *
     * @return array{save: string, undo: string, release: string|null}
     */
    protected function importSavepoint(): array
    {
        return ['save' => 'SAVEPOINT dbs_import_batch', 'undo' => 'ROLLBACK TO SAVEPOINT dbs_import_batch', 'release' => 'RELEASE SAVEPOINT dbs_import_batch'];
    }

    /**
     * After a batch the engine refused because of its rows, before it is undone: the
     * transaction may no longer be usable (SQL Server rolls back or dooms it for some
     * errors), and then the import fails instead of going on without the rows.
     *
     * @throws DatabaseDriverException
     */
    protected function afterRejectedBatch(PDOException $exception): void {}

    public function importTable(TableReference $table): ?ImportTable
    {
        $columns = $this->getColumns($table);

        if ($columns === []) {
            return null;
        }

        $generated = $this->importGeneratedColumns($table, $columns);
        $list = [];

        foreach ($columns as $column) {
            $kind = $this->importValueKind($column->dataType);
            $list[] = new ImportColumn(
                $column->name,
                $column->dataType,
                $kind,
                $this->importScale($column, $kind),
                $column->nullable,
                $column->defaultExpression !== null || $column->autoIncrement,
                in_array($column->name, $generated, true),
                $column->collation,
                $this->importCodePage($column),
            );
        }

        $names = array_map(static fn (ColumnInfo $column): string => $column->name, $columns);
        $excluded = $this->importExcludedIndexes($table);
        $primary = [];
        $unique = [];

        foreach ($this->getIndexes($table) as $index) {
            // Expressions and prefixes of columns are no column names.
            if (! $index->unique || $index->predicate !== null || $index->columns === [] || in_array($index->name, $excluded, true) || array_diff($index->columns, $names) !== []) {
                continue;
            }

            if ($index->primary) {
                $primary[] = $index->columns;
            } else {
                $unique[$index->name] = $index->columns;
            }
        }

        // The fewest columns first, then by name: the same order on every engine.
        uksort($unique, static fn (string $a, string $b): int => [count($unique[$a]), $a] <=> [count($unique[$b]), $b]);
        $keys = [];

        foreach ([...$primary, ...array_values($unique)] as $key) {
            if (! in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return new ImportTable($table, $list, $keys, $this->importIsTransactional($table));
    }

    public function beginImport(ImportWrite $write): void
    {
        $this->pdo();
        $this->endImport();
        self::assertImportWrite($write);
        $options = new QueryOptions(timeoutSeconds: $write->timeoutSeconds);
        $this->import = $write;
        $this->importOptions = $options;

        try {
            $this->openImport($write, $options);
        } catch (PDOException $exception) {
            $error = $this->classifyStatementError($exception, $options);
            $this->endImport();

            throw $error;
        } catch (Throwable $exception) {
            $this->endImport();

            throw $exception;
        }
    }

    public function insertRows(array $rows): ImportBatchResult
    {
        $write = $this->openWrite();

        if ($rows === []) {
            return new ImportBatchResult(0, 0, 0);
        }

        if (count($rows) > $this->maxBatchRows()) {
            throw new QueryExecutionException(sprintf('A batch has at most %d rows.', $this->maxBatchRows()));
        }

        foreach ($rows as $row) {
            if (count($row) !== count($write->columns)) {
                throw new QueryExecutionException('Each row needs one value for each column of the import.');
            }
        }

        $savepoint = $this->importSavepoint();
        $this->importStatement($savepoint['save']);

        try {
            $result = $this->writeRows($write, $rows);
        } catch (RowRejectedException $exception) {
            $this->undoBatch();

            throw $exception;
        } catch (PDOException $exception) {
            if (! $this->isRowRejection($exception)) {
                throw $this->classifyStatementError($exception, $this->importOptions);
            }

            $this->afterRejectedBatch($exception);
            $this->undoBatch();
            $info = $exception->errorInfo;

            throw new RowRejectedException(
                $this->engineMessage($exception),
                sqlState: is_string($info[0] ?? null) ? $info[0] : null,
                engineCode: isset($info[1]) && $info[1] !== '' ? (string) $info[1] : null,
                previous: $exception,
            );
        }

        if ($savepoint['release'] !== null) {
            $this->importStatement($savepoint['release']);
        }

        return $result;
    }

    public function maxBatchRows(): int
    {
        $write = $this->import;

        if ($write === null) {
            return 0;
        }

        // Rows of a table that cannot roll back go in one by one, so that a bad row is
        // the only one left out.
        if (! $write->table->transactional) {
            return 1;
        }

        return max(1, min(500, intdiv($this->importParameterLimit(), max(1, count($write->columns)))));
    }

    public function commitImport(): void
    {
        $write = $this->openWrite();

        try {
            $this->beforeImportCommit($write);
            $this->pdo()->exec('COMMIT');
        } catch (PDOException|DatabaseDriverException $exception) {
            $error = $exception instanceof PDOException ? $this->classifyStatementError($exception, $this->importOptions) : $exception;
            // A failed COMMIT can leave the transaction open (SQLite).
            $this->rollBackQuietly();

            throw $error;
        }
    }

    public function rollBackImport(): void
    {
        $this->openWrite();

        try {
            if ($this->inTransaction()) {
                $this->pdo()->exec('ROLLBACK');
            }
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, $this->importOptions);
        }
    }

    public function endImport(): void
    {
        $options = $this->importOptions;
        $this->import = null;
        $this->importOptions = null;

        if ($options === null || $this->pdo === null) {
            return;
        }

        try {
            if ($this->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }

            $this->closeImport($options);
        } catch (Throwable) {
            // Its settings are unknown now: it can no longer be used.
            $this->disconnect();
        }
    }

    /**
     * "(?, ?, DEFAULT), (…)" for the rows, and the values to bind in order.
     *
     * @param  non-empty-list<list<string|int|bool|RawBytes|MissingValue|null>>  $rows
     * @param  (callable(string|int|bool|RawBytes|null): string)|null  $placeholder
     * @return array{string, list<string|int|bool|RawBytes|null>}
     */
    protected function importValues(array $rows, ?callable $placeholder = null): array
    {
        $groups = [];
        $values = [];

        foreach ($rows as $row) {
            $cells = [];

            foreach ($row as $value) {
                if ($value === MissingValue::Value) {
                    $cells[] = 'DEFAULT';

                    continue;
                }

                $cells[] = $placeholder === null ? '?' : $placeholder($value);
                $values[] = $value;
            }

            $groups[] = '('.implode(', ', $cells).')';
        }

        return [implode(', ', $groups), $values];
    }

    /**
     * @param  list<string|int|bool|RawBytes|null>  $values
     *
     * @throws PDOException
     */
    protected function runImportStatement(string $sql, array $values): PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);

        foreach ($values as $index => $value) {
            match (true) {
                $value instanceof RawBytes => $statement->bindValue($index + 1, $value->bytes, PDO::PARAM_LOB),
                is_int($value) => $statement->bindValue($index + 1, $value, PDO::PARAM_INT),
                is_bool($value) => $statement->bindValue($index + 1, $value, PDO::PARAM_BOOL),
                $value === null => $statement->bindValue($index + 1, null, PDO::PARAM_NULL),
                default => $statement->bindValue($index + 1, $value, PDO::PARAM_STR),
            };
        }

        $statement->execute();

        return $statement;
    }

    /**
     * @param  list<string>  $columns
     */
    protected function quotedImportColumns(array $columns): string
    {
        return implode(', ', array_map($this->quoteIdentifier(...), $columns));
    }

    /**
     * The mapped columns that are not part of the key.
     *
     * @return list<string>
     */
    protected static function importUpdatedColumns(ImportWrite $write): array
    {
        return array_values(array_diff($write->columns, $write->key ?? []));
    }

    /**
     * @return non-empty-list<string>
     */
    protected static function importKey(ImportWrite $write): array
    {
        $key = $write->key ?? [];

        return $key !== [] ? $key : throw new QueryExecutionException('The import has no key for duplicates.');
    }

    private function openWrite(): ImportWrite
    {
        if ($this->import === null) {
            throw new QueryExecutionException('No import is open on this connection.');
        }

        $this->pdo();

        return $this->import;
    }

    /**
     * @throws DatabaseDriverException
     */
    private function importStatement(string $sql): void
    {
        try {
            $this->pdo()->exec($sql);
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, $this->importOptions);
        }
    }

    /**
     * @throws DatabaseDriverException
     */
    private function undoBatch(): void
    {
        $savepoint = $this->importSavepoint();
        $this->importStatement($savepoint['undo']);

        if ($savepoint['release'] !== null) {
            $this->importStatement($savepoint['release']);
        }
    }

    private function rollBackQuietly(): void
    {
        try {
            if ($this->pdo !== null && $this->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }
        } catch (Throwable) {
            $this->disconnect();
        }
    }

    /**
     * @throws QueryExecutionException
     */
    private static function assertImportWrite(ImportWrite $write): void
    {
        if ($write->columns === [] || count(array_unique($write->columns)) !== count($write->columns)) {
            throw new QueryExecutionException('An import needs distinct columns.');
        }

        foreach ($write->columns as $name) {
            $column = $write->table->column($name);

            if ($column === null || $column->generated) {
                throw new QueryExecutionException(sprintf('The column "%s" cannot be written.', $name));
            }
        }

        if ($write->duplicates === DuplicateAction::Report) {
            return;
        }

        $key = $write->key ?? [];
        $sorted = $key;
        sort($sorted);
        $known = array_map(static function (array $columns): array {
            sort($columns);

            return $columns;
        }, $write->table->keys);

        if ($key === [] || array_diff($key, $write->columns) !== [] || ! in_array($sorted, $known, true)) {
            throw new QueryExecutionException('Duplicates are found by a key of the table whose columns are all mapped.');
        }
    }
}
