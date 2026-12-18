<?php

declare(strict_types=1);

namespace App\Drivers\Pdo;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\ExportRowStream;
use App\Data\Database\Export\RawBytes;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\QueryOptions;
use App\Data\Database\Query\TableDataRequest;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Export\ExportFailedException;
use Generator;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * RowExportInterface for PDO drivers (AbstractPdoDriver). The engine opens the snapshot,
 * says what its column types hold and writes literals.
 */
trait PdoRowExport
{
    /** Limits of the export that is open, null when there is none. */
    private ?QueryOptions $exportOptions = null;

    /** The result being read. */
    protected ?PDOStatement $exportStatement = null;

    /** @var list<string> What this export's reads cannot promise. */
    protected array $exportWarnings = [];

    /**
     * Start the read-only transaction and take its snapshot.
     *
     * @throws PDOException
     */
    abstract protected function openSnapshot(QueryOptions $options): void;

    /**
     * End it and restore the session.
     *
     * @throws PDOException
     */
    abstract protected function closeSnapshot(QueryOptions $options): void;

    /**
     * @param  string|null  $declaredType  The table column's type, when the rows come from a table.
     */
    abstract protected function exportColumn(string $name, ?string $resultType, ?string $declaredType): ExportColumn;

    public function beginExport(int $timeoutSeconds): void
    {
        $this->pdo();
        $this->endExport();
        $options = new QueryOptions(timeoutSeconds: $timeoutSeconds, readOnly: true);
        $this->exportOptions = $options;
        $this->exportWarnings = [];

        try {
            $this->openSnapshot($options);
        } catch (PDOException $exception) {
            $this->endExport();

            throw $this->classifyStatementError($exception, $options);
        }
    }

    public function endExport(): void
    {
        $options = $this->exportOptions;
        $this->exportOptions = null;

        if ($options === null || $this->pdo === null) {
            $this->exportStatement = null;

            return;
        }

        try {
            $this->closeStream();
            $this->closeSnapshot($options);
        } catch (Throwable) {
            // It might stay read-only: it can no longer be used.
            $this->exportStatement = null;
            $this->disconnect();
        }
    }

    public function exportWarnings(): array
    {
        return $this->exportWarnings;
    }

    public function streamTable(TableReference $table, TableDataRequest $request, array $keys = []): ExportRowStream
    {
        $this->closePreviousStream();
        $columns = $this->getColumns($table);
        $types = [];

        foreach ($columns as $column) {
            $types[$column->name] = $column->dataType;
        }

        $parts = $this->tableSelect($table, $request, $columns);
        $bindings = $parts['bindings'];
        $where = $parts['where'];

        if ($keys !== []) {
            $where .= ($where === '' ? ' WHERE ' : ' AND ').$this->keysCondition($keys, $types, $bindings);
        }

        return $this->stream($parts['select'].$where.$parts['order'], $bindings, $types);
    }

    public function streamQuery(string $sql): ExportRowStream
    {
        $this->closePreviousStream();

        return $this->stream($sql, [], []);
    }

    /**
     * Run the statement; its rows are read as they are asked for.
     *
     * @param  list<scalar|null>  $bindings
     * @param  array<array-key, string>  $types  The table's column types by name; [] for a statement of the user.
     */
    private function stream(string $sql, array $bindings, array $types): ExportRowStream
    {
        try {
            $statement = $this->openStream($sql, $bindings);
            $this->exportStatement = $statement;

            if ($statement->columnCount() === 0) {
                throw new ExportFailedException('no_rows_returned', 'The statement returns no rows, so there is nothing to export.');
            }

            $columns = [];

            foreach ($this->resultColumns($statement, $statement->columnCount()) as $column) {
                $columns[] = $this->exportColumn($column->name, $column->nativeType, $types[$column->name] ?? null);
            }
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, $this->exportOptions);
        }

        return new ExportRowStream($columns, $this->streamRows($statement, $columns));
    }

    /**
     * @param  list<scalar|null>  $bindings
     *
     * @throws PDOException
     */
    protected function openStream(string $sql, array $bindings): PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        $this->bind($statement, $bindings);
        $statement->execute();

        return $statement;
    }

    /**
     * @param  list<ExportColumn>  $columns
     * @return Generator<int, list<bool|int|float|string|RawBytes|null>>
     *
     * @throws DatabaseDriverException
     * @throws ExportFailedException
     */
    private function streamRows(PDOStatement $statement, array $columns): Generator
    {
        try {
            while (($row = $this->nextRow($statement)) !== null) {
                $cells = [];

                foreach ($row as $index => $value) {
                    $cells[] = $this->exportValue($value, $columns[$index], $statement, $index);
                }

                yield $cells;
            }

            $this->finishStream($statement);
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, $this->exportOptions);
        }
    }

    /**
     * @return list<mixed>|null
     *
     * @throws PDOException
     */
    protected function nextRow(PDOStatement $statement): ?array
    {
        $row = $statement->fetch(PDO::FETCH_NUM);

        return is_array($row) ? $row : null;
    }

    /**
     * Every row was read.
     *
     * @throws PDOException
     * @throws ExportFailedException
     */
    protected function finishStream(PDOStatement $statement): void
    {
        $this->closeStream();
    }

    /**
     * @throws PDOException
     */
    protected function closeStream(): void
    {
        $this->exportStatement?->closeCursor();
        $this->exportStatement = null;
    }

    /**
     * @param  int  $index  Position of the value in the statement's current row.
     */
    protected function exportValue(mixed $value, ExportColumn $column, PDOStatement $statement, int $index): bool|int|float|string|RawBytes|null
    {
        if (is_resource($value)) {
            $value = stream_get_contents($value);

            return is_string($value) ? new RawBytes($value) : throw self::unreadable($column);
        }

        if (is_string($value)) {
            return $column->binary || ! mb_check_encoding($value, 'UTF-8') ? new RawBytes($value) : $value;
        }

        return $value === null || is_scalar($value) ? $value : throw self::unreadable($column);
    }

    private static function unreadable(ExportColumn $column): ExportFailedException
    {
        return new ExportFailedException('read_failed', sprintf('A value of the column "%s" could not be read.', $column->name));
    }

    /**
     * @param  non-empty-list<array<string, scalar>>  $keys
     * @param  array<array-key, string>  $types  The types of every column of the table, by name.
     * @param  list<scalar|null>  $bindings
     */
    protected function keysCondition(array $keys, array $types, array &$bindings): string
    {
        $names = array_map('strval', array_keys($keys[0]));
        $this->assertKnownColumns($names, array_map('strval', array_keys($types)));

        foreach ($keys as $key) {
            foreach ($names as $name) {
                $bindings[] = $key[$name];
            }
        }

        $quoted = array_map(fn (string $name): string => $this->comparedColumn($name, $types[$name]), $names);

        if (count($names) === 1) {
            return $quoted[0].' IN ('.implode(', ', array_fill(0, count($keys), '?')).')';
        }

        $row = '('.implode(', ', array_fill(0, count($names), '?')).')';

        return '('.implode(', ', $quoted).') IN ('.$this->keyRowsPrefix().implode(', ', array_fill(0, count($keys), $row)).')';
    }

    /**
     * What comes before the list of key rows in "(a, b) IN (…)".
     */
    protected function keyRowsPrefix(): string
    {
        return '';
    }

    private function closePreviousStream(): void
    {
        try {
            $this->closeStream();
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, $this->exportOptions);
        }
    }
}
