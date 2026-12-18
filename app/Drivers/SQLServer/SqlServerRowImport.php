<?php

declare(strict_types=1);

namespace App\Drivers\SQLServer;

use App\Data\Database\Export\RawBytes;
use App\Data\Database\Import\ImportBatchResult;
use App\Data\Database\Import\ImportWrite;
use App\Data\Database\Metadata\ColumnInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\QueryOptions;
use App\Data\Import\DetectedField;
use App\Data\Import\MissingValue;
use App\Enums\DetectedType;
use App\Enums\DuplicateAction;
use App\Enums\ImportValueKind;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Database\RowRejectedException;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Imports on SQL Server: one transaction, a savepoint per batch, at most 2,000 bound
 * values per statement (the server takes 2,100). Duplicates are kept with INSERT …
 * WHERE NOT EXISTS and updated with UPDATE … FROM before it, both reading the rows
 * from a VALUES list. A mapped identity column turns IDENTITY_INSERT on for the import.
 */
trait SqlServerRowImport
{
    /** The table whose IDENTITY_INSERT the import turned on. */
    private ?string $importIdentityTable = null;

    /** The identity column of the import's table, if it has one. */
    private ?string $importIdentity = null;

    /** DATEFORMAT and NOCOUNT of the session before the import. */
    private string $importDateFormat = 'mdy';

    private bool $importNoCount = false;

    /**
     * Errors caused by the values of the rows: keys, checks, NULLs, lengths, conversions,
     * overflows, and errors raised by triggers (50000 and up).
     */
    private const ROW_ERRORS = [515, 547, 2601, 2627, 2628, 8152, 220, 232, 241, 242, 245, 293, 295, 296, 517, 8114, 8115, 8134, 8169, 9400, 9402, 9410, 9411, 9420, 9421, 9422, 9436, 9455, 6522, 544];

    private const DATE_FORMATS = ['mdy', 'dmy', 'ymd', 'ydm', 'myd', 'dym'];

    protected function importValueKind(string $dataType): ImportValueKind
    {
        return match (strtolower((string) preg_replace('/\(.*$/', '', trim($dataType)))) {
            'int', 'bigint', 'smallint', 'tinyint' => ImportValueKind::Integer,
            'decimal', 'numeric', 'money', 'smallmoney' => ImportValueKind::Decimal,
            'float', 'real' => ImportValueKind::Float,
            'bit' => ImportValueKind::Boolean,
            'date' => ImportValueKind::Date,
            'datetime', 'datetime2', 'smalldatetime', 'datetimeoffset' => ImportValueKind::DateTime,
            'time' => ImportValueKind::Time,
            'binary', 'varbinary', 'image' => ImportValueKind::Binary,
            'char', 'varchar', 'nchar', 'nvarchar', 'text', 'ntext', 'uniqueidentifier', 'xml', 'sysname' => ImportValueKind::Text,
            default => ImportValueKind::Other,
        };
    }

    protected function importScale(ColumnInfo $column, ImportValueKind $kind): ?int
    {
        $type = strtolower((string) preg_replace('/\(.*$/', '', $column->dataType));

        return match (true) {
            in_array($type, ['money', 'smallmoney'], true) => 4,
            $kind === ImportValueKind::Decimal => $column->scale,
            $type === 'datetime' => 3,
            $type === 'smalldatetime' => 0,
            $kind === ImportValueKind::DateTime, $kind === ImportValueKind::Time => preg_match('/\((\d+)\)/', $column->dataType, $match) === 1 ? (int) $match[1] : 7,
            default => null,
        };
    }

    protected function importIsTransactional(TableReference $table): bool
    {
        return true;
    }

    protected function importParameterLimit(): int
    {
        return 2000;
    }

    protected function importGeneratedColumns(TableReference $table, array $columns): array
    {
        return array_values(array_map(
            static fn (ColumnInfo $column): string => $column->name,
            array_filter($columns, static fn (ColumnInfo $column): bool => $column->generationExpression !== null
                || in_array(strtolower($column->dataType), ['timestamp', 'rowversion'], true)),
        ));
    }

    protected function importCodePage(ColumnInfo $column): ?string
    {
        $type = strtolower((string) preg_replace('/\(.*$/', '', $column->dataType));

        return in_array($type, ['char', 'varchar', 'text'], true) && $column->collation !== null ? $this->codePageOf($column->collation) : null;
    }

    protected function importSavepoint(): array
    {
        return ['save' => 'SAVE TRANSACTION dbs_import_batch', 'undo' => 'ROLLBACK TRANSACTION dbs_import_batch', 'release' => null];
    }

    public function importColumnType(DetectedField $field): string
    {
        return match ($field->type) {
            DetectedType::Integer => match (true) {
                $field->digits <= 18 => 'bigint',
                $field->digits <= 38 => sprintf('decimal(%d,0)', $field->digits),
                default => 'nvarchar(max)',
            },
            DetectedType::Decimal => $field->digits + 4 <= 38 ? sprintf('decimal(%d,%d)', $field->digits + 4, $field->scale) : 'nvarchar(max)',
            DetectedType::Boolean => 'bit',
            DetectedType::Date => 'date',
            DetectedType::DateTime => $field->scale <= 7 ? 'datetime2' : 'nvarchar(max)',
            DetectedType::Text => $field->maxLength <= 100 ? 'nvarchar(255)' : 'nvarchar(max)',
            DetectedType::Binary => 'varbinary(max)',
        };
    }

    protected function openImport(ImportWrite $write, QueryOptions $options): void
    {
        $pdo = $this->pdo();
        $pdo->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, max(1, $options->timeoutSeconds));
        $session = $this->firstRow('SELECT date_format, CAST(@@OPTIONS & 512 AS int) FROM sys.dm_exec_sessions WHERE session_id = @@SPID') ?? [];
        $this->importDateFormat = in_array($session[0] ?? null, self::DATE_FORMATS, true) ? (string) $session[0] : 'mdy';
        $this->importNoCount = (int) ($session[1] ?? 0) !== 0;
        // Dates of datetime and smalldatetime are read year, month, day.
        $pdo->exec('SET DATEFORMAT ymd');
        $pdo->exec('SET NOCOUNT ON');
        $table = $this->qualifiedTableName($write->table->table);
        $db = $this->quoteIdentifier($write->table->table->database ?? $this->currentDatabase);
        $identity = $this->select("SELECT name FROM {$db}.sys.identity_columns WHERE object_id = OBJECT_ID(?)", [$table])[0]['name'] ?? null;
        $this->importIdentity = is_string($identity) ? $identity : null;

        if ($this->importIdentity !== null && in_array($this->importIdentity, $write->columns, true)) {
            $pdo->exec('SET IDENTITY_INSERT '.$table.' ON');
            $this->importIdentityTable = $table;
        }

        $pdo->exec('BEGIN TRANSACTION');
    }

    protected function closeImport(QueryOptions $options): void
    {
        $pdo = $this->pdo();
        $table = $this->importIdentityTable;
        $this->importIdentityTable = $this->importIdentity = null;

        if ($table !== null) {
            $pdo->exec('SET IDENTITY_INSERT '.$table.' OFF');
        }

        $pdo->exec('SET DATEFORMAT '.$this->importDateFormat);
        $pdo->exec($this->importNoCount ? 'SET NOCOUNT ON' : 'SET NOCOUNT OFF');
    }

    /**
     * Rows that leave out the same columns (their defaults apply) go in one statement each.
     */
    protected function writeRows(ImportWrite $write, array $rows): ImportBatchResult
    {
        $this->assertConvertible($write, $rows);

        if ($write->duplicates === DuplicateAction::Report) {
            $this->runImportStatement(...$this->insertStatement($write, $write->columns, $rows));

            return new ImportBatchResult(count($rows), 0, 0);
        }

        $key = self::importKey($write);
        $groups = [];

        foreach ($rows as $row) {
            $present = array_keys(array_filter($row, static fn (mixed $value): bool => $value !== MissingValue::Value));
            $groups[implode(',', $present)][] = $row;
        }

        $inserted = $updated = 0;

        foreach ($groups as $positions => $group) {
            $indexes = array_map('intval', explode(',', (string) $positions));
            $columns = array_map(static fn (int $index): string => $write->columns[$index], $indexes);
            $values = array_map(static fn (array $row): array => array_map(static fn (int $index): mixed => $row[$index], $indexes), $group);

            // A key that takes its default cannot be looked for: the row goes in as it is.
            if (array_diff($key, $columns) !== []) {
                $this->runImportStatement(...$this->insertStatement($write, $columns, $values));
                $inserted += count($group);

                continue;
            }

            if ($write->duplicates === DuplicateAction::Update) {
                $updated += $this->updateExisting($write, $columns, $key, $values);
            }

            [$list, $bindings] = $this->derivedRows($write, $columns, $values);
            $quoted = $this->quotedImportColumns($columns);
            $inserted += $this->countOf($this->runImportStatement(sprintf(
                'INSERT INTO %1$s (%2$s) SELECT %3$s FROM (VALUES %4$s) AS v (%2$s) WHERE NOT EXISTS (SELECT 1 FROM %1$s AS d WITH (UPDLOCK, HOLDLOCK) WHERE %5$s); SELECT @@ROWCOUNT AS dbs_rows',
                $this->qualifiedTableName($write->table->table),
                $quoted,
                implode(', ', array_map(fn (string $column): string => 'v.'.$this->quoteIdentifier($column), $columns)),
                $list,
                $this->keyMatch($key),
            ), $bindings));
        }

        return new ImportBatchResult($inserted, $updated, count($rows) - $inserted - $updated);
    }

    protected function isRowRejection(PDOException $exception): bool
    {
        $code = (int) ($exception->errorInfo[1] ?? 0);

        return in_array($code, self::ROW_ERRORS, true) || $code >= 50000;
    }

    /**
     * Some errors end the whole transaction (a trigger's error, XACT_ABORT): then nothing
     * of the import is left and it cannot go on without the rows.
     */
    protected function afterRejectedBatch(PDOException $exception): void
    {
        try {
            $state = (int) ($this->firstRow('SELECT XACT_STATE()')[0] ?? 0);

            if ($state === 1) {
                return;
            }

            if ($state === -1) {
                $this->pdo()->exec('ROLLBACK');
            }
        } catch (PDOException $error) {
            throw $this->classifyStatementError($error, null);
        }

        throw new QueryExecutionException(sprintf('SQL Server rolled back the whole import after this error, so no row was kept: %s', $this->engineMessage($exception)));
    }

    /**
     * Binary values are bound as bytes: SQL Server does not turn text into binary itself.
     */
    protected function runImportStatement(string $sql, array $values): PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        $bytes = [];

        foreach ($values as $index => $value) {
            if ($value instanceof RawBytes) {
                // bindParam keeps a reference until execute().
                $bytes[$index] = $value->bytes;
                $statement->bindParam($index + 1, $bytes[$index], PDO::PARAM_LOB, 0, PDO::SQLSRV_ENCODING_BINARY);

                continue;
            }

            match (true) {
                is_int($value) => $statement->bindValue($index + 1, $value, PDO::PARAM_INT),
                is_bool($value) => $statement->bindValue($index + 1, $value ? 1 : 0, PDO::PARAM_INT),
                $value === null => $statement->bindValue($index + 1, null, PDO::PARAM_NULL),
                default => $statement->bindValue($index + 1, $value, PDO::PARAM_STR),
            };
        }

        $statement->execute();

        return $statement;
    }

    /**
     * A text SQL Server cannot convert to a date, a time, a number or a uniqueidentifier
     * ends the whole transaction (error 241, 245…), not only the statement. Such values are
     * looked for first with TRY_CONVERT, which only says no, and refused as bad rows.
     *
     * @param  non-empty-list<list<string|int|bool|RawBytes|MissingValue|null>>  $rows
     *
     * @throws RowRejectedException
     * @throws PDOException
     */
    private function assertConvertible(ImportWrite $write, array $rows): void
    {
        $tests = $values = [];

        foreach ($write->columns as $index => $name) {
            $column = $write->table->column($name);
            $type = strtolower((string) $column?->dataType);
            $checked = in_array($column?->kind, [ImportValueKind::Integer, ImportValueKind::Decimal, ImportValueKind::Float, ImportValueKind::Date, ImportValueKind::DateTime, ImportValueKind::Time], true)
                || $type === 'uniqueidentifier';

            if (! $checked || preg_match('/^[a-z0-9]+(\(\s*\d+\s*(,\s*\d+\s*)?\))?$/', $type) !== 1) {
                continue;
            }

            foreach ($rows as $row) {
                if (is_string($row[$index])) {
                    $values[] = [$index, $row[$index]];
                }
            }

            $tests[$index] = sprintf('(v.c = %d AND TRY_CONVERT(%s, v.x) IS NULL)', $index, $type);
        }

        if ($values === []) {
            return;
        }

        $statement = $this->runImportStatement(
            'SELECT TOP (1) v.c FROM (VALUES '.implode(', ', array_map(static fn (array $value): string => '('.$value[0].', ?)', $values)).') AS v (c, x) WHERE '.implode(' OR ', $tests),
            array_column($values, 1),
        );
        $bad = $statement->fetchColumn();
        $statement->closeCursor();

        if (is_numeric($bad)) {
            $name = $write->columns[(int) $bad];

            throw new RowRejectedException(sprintf('A value of the column "%s" cannot be converted to %s.', $name, (string) $write->table->column($name)?->dataType));
        }
    }

    /**
     * @param  list<string>  $columns
     * @param  non-empty-list<list<string|int|bool|RawBytes|MissingValue|null>>  $rows
     * @return array{string, list<string|int|bool|RawBytes|null>}
     */
    private function insertStatement(ImportWrite $write, array $columns, array $rows): array
    {
        $groups = $bindings = [];

        foreach ($rows as $row) {
            $cells = [];

            foreach ($row as $index => $value) {
                if ($value === MissingValue::Value) {
                    $cells[] = 'DEFAULT';

                    continue;
                }

                $cells[] = $this->placeholder($write, $columns[$index]);
                $bindings[] = $value;
            }

            $groups[] = '('.implode(', ', $cells).')';
        }

        return ['INSERT INTO '.$this->qualifiedTableName($write->table->table).' ('.$this->quotedImportColumns($columns).') VALUES '.implode(', ', $groups), $bindings];
    }

    /**
     * The rows as a VALUES list (no DEFAULT there: the caller groups rows without it).
     *
     * @param  list<string>  $columns
     * @param  list<list<mixed>>  $rows
     * @return array{string, list<string|int|bool|RawBytes|null>}
     */
    private function derivedRows(ImportWrite $write, array $columns, array $rows): array
    {
        $groups = $bindings = [];

        foreach ($rows as $row) {
            $groups[] = '('.implode(', ', array_map(fn (string $column): string => $this->placeholder($write, $column), $columns)).')';

            foreach ($row as $value) {
                /** @var string|int|bool|RawBytes|null $value Missing values were grouped out. */
                $bindings[] = $value;
            }
        }

        return [implode(', ', $groups), $bindings];
    }

    /**
     * Rows that exist are updated (or only counted when every mapped column is the key).
     *
     * @param  list<string>  $columns
     * @param  non-empty-list<string>  $key
     * @param  list<list<mixed>>  $rows
     */
    private function updateExisting(ImportWrite $write, array $columns, array $key, array $rows): int
    {
        [$list, $bindings] = $this->derivedRows($write, $columns, $rows);
        $table = $this->qualifiedTableName($write->table->table);
        $from = sprintf('FROM %s AS d JOIN (VALUES %s) AS v (%s) ON %s', $table, $list, $this->quotedImportColumns($columns), $this->keyMatch($key));
        // An identity column cannot be updated.
        $updated = array_values(array_diff($columns, $key, [$this->importIdentity]));

        if ($updated === []) {
            return $this->countOf($this->runImportStatement('SELECT COUNT(*) AS dbs_rows '.$from, $bindings));
        }

        $sets = array_map(fn (string $column): string => 'd.'.$this->quoteIdentifier($column).' = v.'.$this->quoteIdentifier($column), $updated);

        return $this->countOf($this->runImportStatement('UPDATE d SET '.implode(', ', $sets).' '.$from.'; SELECT @@ROWCOUNT AS dbs_rows', $bindings));
    }

    /**
     * @param  non-empty-list<string>  $key
     */
    private function keyMatch(array $key): string
    {
        return implode(' AND ', array_map(fn (string $column): string => 'd.'.$this->quoteIdentifier($column).' = v.'.$this->quoteIdentifier($column), $key));
    }

    private function placeholder(ImportWrite $write, string $column): string
    {
        return $write->table->column($column)?->kind === ImportValueKind::Binary ? 'CAST(? AS varbinary(max))' : '?';
    }

    /**
     * The number the batch's last SELECT gives.
     *
     * @throws PDOException
     */
    private function countOf(PDOStatement $statement): int
    {
        $count = 0;

        do {
            if ($statement->columnCount() > 0) {
                $value = $statement->fetchColumn();
                $count = is_numeric($value) ? (int) $value : $count;
            }
        } while ($statement->nextRowset());

        $statement->closeCursor();

        return $count;
    }
}
