<?php

declare(strict_types=1);

namespace App\Drivers\PostgreSQL;

use App\Data\Database\Import\ImportBatchResult;
use App\Data\Database\Import\ImportWrite;
use App\Data\Database\Metadata\ColumnInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\QueryOptions;
use App\Data\Import\DetectedField;
use App\Enums\DetectedType;
use App\Enums\DuplicateAction;
use App\Enums\ImportValueKind;
use PDO;
use PDOException;

/**
 * Imports on PostgreSQL: ON CONFLICT for duplicates, and sequences moved past the ids
 * that were imported, so that the next insert of an application works.
 */
trait PostgreSqlRowImport
{
    protected function importValueKind(string $dataType): ImportValueKind
    {
        $type = strtolower(trim($dataType));

        if (str_ends_with($type, ']')) {
            return ImportValueKind::Other;
        }

        $base = trim((string) preg_replace(['/\(.*?\)/', '/\s+/'], ['', ' '], $type));

        return match ($base) {
            'smallint', 'integer', 'bigint' => ImportValueKind::Integer,
            'numeric', 'decimal' => ImportValueKind::Decimal,
            'real', 'double precision' => ImportValueKind::Float,
            'boolean' => ImportValueKind::Boolean,
            'date' => ImportValueKind::Date,
            'timestamp without time zone', 'timestamp with time zone' => ImportValueKind::DateTime,
            'time without time zone', 'time with time zone' => ImportValueKind::Time,
            'bytea' => ImportValueKind::Binary,
            'text', 'character varying', 'character', '"char"', 'name', 'uuid', 'json', 'jsonb', 'xml', 'citext' => ImportValueKind::Text,
            default => ImportValueKind::Other,
        };
    }

    protected function importScale(ColumnInfo $column, ImportValueKind $kind): ?int
    {
        return match ($kind) {
            // numeric without a scale keeps every digit.
            ImportValueKind::Decimal => $column->scale,
            ImportValueKind::DateTime, ImportValueKind::Time => preg_match('/\((\d+)\)/', $column->dataType, $match) === 1 ? (int) $match[1] : 6,
            default => null,
        };
    }

    protected function importIsTransactional(TableReference $table): bool
    {
        return true;
    }

    public function importColumnType(DetectedField $field): string
    {
        return match ($field->type) {
            DetectedType::Integer => match (true) {
                $field->digits <= 18 => 'bigint',
                $field->digits <= 1000 => sprintf('numeric(%d,0)', $field->digits),
                default => 'text',
            },
            DetectedType::Decimal => $field->digits + 4 <= 1000 ? sprintf('numeric(%d,%d)', $field->digits + 4, $field->scale) : 'text',
            DetectedType::Boolean => 'boolean',
            DetectedType::Date => 'date',
            DetectedType::DateTime => $field->scale <= 6 ? 'timestamp' : 'text',
            DetectedType::Text => $field->maxLength <= 100 ? 'varchar(255)' : 'text',
            DetectedType::Binary => 'bytea',
        };
    }

    protected function openImport(ImportWrite $write, QueryOptions $options): void
    {
        $pdo = $this->pdo();
        $pdo->exec('BEGIN');
        $pdo->exec('SET LOCAL statement_timeout = '.($options->timeoutSeconds * 1000));
        // Dates that are not ISO are read one way only.
        $pdo->exec("SET LOCAL datestyle = 'ISO, YMD'");
    }

    protected function closeImport(QueryOptions $options): void
    {
        // SET LOCAL ended with the transaction.
    }

    protected function writeRows(ImportWrite $write, array $rows): ImportBatchResult
    {
        [$values, $bindings] = $this->importValues($rows);
        $overriding = $this->versionNum >= 100000 && array_filter(
            $write->columns,
            fn (string $name): bool => in_array($name, $this->identityColumns($write), true),
        ) !== [];
        $sql = 'INSERT INTO '.$this->qualifiedTableName($write->table->table).' ('.$this->quotedImportColumns($write->columns).')'
            .($overriding ? ' OVERRIDING SYSTEM VALUE' : '').' VALUES '.$values;
        $count = count($rows);

        if ($write->duplicates === DuplicateAction::Report) {
            return new ImportBatchResult($this->runImportStatement($sql, $bindings)->rowCount(), 0, 0);
        }

        $key = self::importKey($write);
        $conflict = ' ON CONFLICT ('.$this->quotedImportColumns($key).')';

        if ($write->duplicates === DuplicateAction::Keep) {
            $inserted = $this->runImportStatement($sql.$conflict.' DO NOTHING', $bindings)->rowCount();

            return new ImportBatchResult($inserted, 0, $count - $inserted);
        }

        $updated = self::importUpdatedColumns($write);
        $sets = array_map(fn (string $column): string => $this->quoteIdentifier($column).' = EXCLUDED.'.$this->quoteIdentifier($column), $updated === [] ? [$key[0]] : $updated);
        // xmax is 0 for a row this statement inserted.
        $flags = $this->runImportStatement($sql.$conflict.' DO UPDATE SET '.implode(', ', $sets).' RETURNING (xmax = 0)', $bindings)->fetchAll(PDO::FETCH_COLUMN);
        $inserted = count(array_filter($flags, static fn (mixed $flag): bool => $flag === true || $flag === 't'));

        return new ImportBatchResult($inserted, $count - $inserted, 0);
    }

    /**
     * Sequences of the mapped columns move to the table's largest value when it is past
     * their next value; never back.
     */
    protected function beforeImportCommit(ImportWrite $write): void
    {
        $table = $this->qualifiedTableName($write->table->table);

        foreach ($write->columns as $name) {
            if ($write->table->column($name)?->kind !== ImportValueKind::Integer) {
                continue;
            }

            $sequence = $this->select('SELECT pg_get_serial_sequence(?, ?) AS s', [$table, $name])[0]['s'] ?? null;

            if (! is_string($sequence)) {
                continue;
            }

            $state = $this->select(
                'SELECT s.last_value, s.is_called, q.seqincrement FROM '.$sequence.' s, pg_sequence q WHERE q.seqrelid = CAST(? AS regclass)',
                [$sequence],
            )[0] ?? null;
            $largest = $this->select('SELECT MAX('.$this->quoteIdentifier($name).') AS m FROM '.$table)[0]['m'] ?? null;

            if ($state === null || ! is_numeric($largest) || (int) $state['seqincrement'] <= 0) {
                continue;
            }

            $next = $state['is_called'] ? (int) $state['last_value'] + (int) $state['seqincrement'] : (int) $state['last_value'];

            if ((int) $largest >= $next) {
                $this->select('SELECT setval(CAST(? AS regclass), ?)', [$sequence, (int) $largest]);
            }
        }
    }

    protected function isRowRejection(PDOException $exception): bool
    {
        $state = (string) ($exception->errorInfo[0] ?? '');

        return str_starts_with($state, '22') || str_starts_with($state, '23') || in_array($state, ['21000', 'P0001'], true);
    }

    /**
     * @return list<string>
     */
    private function identityColumns(ImportWrite $write): array
    {
        return array_values(array_map(
            static fn ($column): string => $column->name,
            array_filter($write->table->columns, static fn ($column): bool => $column->hasDefault && $column->kind === ImportValueKind::Integer),
        ));
    }
}
