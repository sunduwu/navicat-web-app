<?php

declare(strict_types=1);

namespace App\Drivers\SQLite;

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
use App\Exceptions\Database\RowRejectedException;
use PDOException;

/**
 * Imports on SQLite: one row at a time inside the batch's savepoint (VALUES has no
 * DEFAULT), the write lock taken at the start. SQLite keeps any value in any column: the
 * import checks values before they get here.
 */
trait SqliteRowImport
{
    protected function importValueKind(string $dataType): ImportValueKind
    {
        $type = strtoupper(trim($dataType));

        // The rules of column affinity, with the names that say more first.
        return match (true) {
            $type === '' => ImportValueKind::Other,
            str_contains($type, 'BOOL') => ImportValueKind::Boolean,
            str_contains($type, 'INT') => ImportValueKind::Integer,
            preg_match('/^(DATETIME|TIMESTAMP)\b/', $type) === 1 => ImportValueKind::DateTime,
            preg_match('/^DATE\b/', $type) === 1 => ImportValueKind::Date,
            preg_match('/^TIME\b/', $type) === 1 => ImportValueKind::Time,
            str_contains($type, 'CHAR') || str_contains($type, 'CLOB') || str_contains($type, 'TEXT') => ImportValueKind::Text,
            str_contains($type, 'BLOB') => ImportValueKind::Binary,
            str_contains($type, 'REAL') || str_contains($type, 'FLOA') || str_contains($type, 'DOUB') => ImportValueKind::Float,
            str_contains($type, 'DEC') || str_contains($type, 'NUMERIC') => ImportValueKind::Decimal,
            default => ImportValueKind::Other,
        };
    }

    protected function importScale(ColumnInfo $column, ImportValueKind $kind): ?int
    {
        return $kind === ImportValueKind::Decimal && preg_match('/\(\s*\d+\s*,\s*(\d+)\s*\)/', $column->dataType, $match) === 1 ? (int) $match[1] : null;
    }

    protected function importIsTransactional(TableReference $table): bool
    {
        return true;
    }

    /**
     * pragma_index_list marks partial indexes; getIndexes() does not say so.
     */
    protected function importExcludedIndexes(TableReference $table): array
    {
        return array_map(
            static fn (array $row): string => (string) $row['name'],
            $this->select('SELECT name FROM pragma_index_list(?, ?) WHERE partial = 1', [$table->name, $this->databaseOf($table)]),
        );
    }

    protected function importParameterLimit(): int
    {
        return PHP_INT_MAX; // one row per statement
    }

    public function importColumnType(DetectedField $field): string
    {
        return match ($field->type) {
            // Larger integers become floating point numbers in an INTEGER or NUMERIC column.
            DetectedType::Integer => $field->digits <= 18 ? 'INTEGER' : 'TEXT',
            DetectedType::Decimal => $field->digits <= 15 ? 'NUMERIC' : 'TEXT',
            DetectedType::Boolean => 'INTEGER',
            DetectedType::Date, DetectedType::DateTime, DetectedType::Text => 'TEXT',
            DetectedType::Binary => 'BLOB',
        };
    }

    protected function openImport(ImportWrite $write, QueryOptions $options): void
    {
        $this->beginStatement($options);
        // The write lock now, not when the first row is written: waiting for it later can fail.
        $this->pdo()->exec('BEGIN IMMEDIATE');
    }

    protected function closeImport(QueryOptions $options): void
    {
        $this->endStatement($options, true);
    }

    protected function writeRows(ImportWrite $write, array $rows): ImportBatchResult
    {
        $table = $this->qualifiedTableName($write->table->table);
        $inserted = $updated = $kept = 0;

        foreach ($rows as $row) {
            $columns = [];
            $values = [];

            foreach ($row as $index => $value) {
                if ($value !== MissingValue::Value) {
                    $columns[] = $write->columns[$index];
                    $values[] = $value;
                }
            }

            if ($write->duplicates === DuplicateAction::Report) {
                $this->runImportStatement($this->insertSql($table, $columns), $values);
                $inserted++;

                continue;
            }

            $key = self::importKey($write);

            if (array_diff($key, $columns) !== []) {
                throw new RowRejectedException('The row has no value for every column of the key.');
            }

            if ($this->runImportStatement($this->insertSql($table, $columns).' ON CONFLICT ('.$this->quotedImportColumns($key).') DO NOTHING', $values)->rowCount() === 1) {
                $inserted++;
            } elseif ($write->duplicates === DuplicateAction::Keep) {
                $kept++;
            } else {
                $this->updateRow($table, $key, array_combine($columns, $values));
                $updated++;
            }
        }

        return new ImportBatchResult($inserted, $updated, $kept);
    }

    /**
     * @param  list<string>  $columns
     */
    private function insertSql(string $table, array $columns): string
    {
        if ($columns === []) {
            return $this->insertDefaultsSql($table);
        }

        return 'INSERT INTO '.$table.' ('.$this->quotedImportColumns($columns).') VALUES ('.implode(', ', array_fill(0, count($columns), '?')).')';
    }

    /**
     * @param  non-empty-list<string>  $key
     * @param  array<string, string|int|bool|RawBytes|null>  $values
     *
     * @throws PDOException
     */
    private function updateRow(string $table, array $key, array $values): void
    {
        $sets = array_diff_key($values, array_flip($key));

        if ($sets === []) {
            return;
        }

        $bindings = array_values($sets);
        $where = [];

        foreach ($key as $column) {
            $where[] = $this->quoteIdentifier($column).' = ?';
            $bindings[] = $values[$column];
        }

        $this->runImportStatement(
            'UPDATE '.$table.' SET '.implode(', ', array_map(fn (string $column): string => $this->quoteIdentifier($column).' = ?', array_keys($sets))).' WHERE '.implode(' AND ', $where),
            $bindings,
        );
    }

    protected function isRowRejection(PDOException $exception): bool
    {
        // SQLITE_TOOBIG, SQLITE_CONSTRAINT, SQLITE_MISMATCH; extended codes keep the primary one in the low byte.
        return in_array(((int) ($exception->errorInfo[1] ?? 0)) & 0xFF, [18, 19, 20], true);
    }
}
