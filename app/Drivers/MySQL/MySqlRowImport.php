<?php

declare(strict_types=1);

namespace App\Drivers\MySQL;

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
 * Imports on MySQL and MariaDB: strict mode, so that a value is stored as it is or refused,
 * and statements kept under max_allowed_packet, which would drop the connection.
 *
 * Duplicates are found by any unique key of the table (ON DUPLICATE KEY UPDATE), not only
 * by the chosen one.
 */
trait MySqlRowImport
{
    /** @var array{string, int}|null sql_mode and innodb_lock_wait_timeout before the import. */
    private ?array $settingsBeforeImport = null;

    /** Bytes one statement may have. */
    private int $importPacketLimit = 0;

    protected function importValueKind(string $dataType): ImportValueKind
    {
        $base = (string) preg_replace('/[\s(].*$/s', '', strtolower(trim($dataType)));

        return match (true) {
            in_array($base, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'year'], true) => ImportValueKind::Integer,
            in_array($base, ['decimal', 'numeric', 'dec', 'fixed'], true) => ImportValueKind::Decimal,
            in_array($base, ['float', 'double', 'real'], true) => ImportValueKind::Float,
            $base === 'date' => ImportValueKind::Date,
            in_array($base, ['datetime', 'timestamp'], true) => ImportValueKind::DateTime,
            $base === 'time' => ImportValueKind::Time,
            in_array($base, ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob'], true) => ImportValueKind::Binary,
            in_array($base, ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'enum', 'set', 'json'], true) => ImportValueKind::Text,
            default => ImportValueKind::Other,
        };
    }

    protected function importScale(ColumnInfo $column, ImportValueKind $kind): ?int
    {
        return match ($kind) {
            ImportValueKind::Decimal => $column->scale ?? 0,
            ImportValueKind::DateTime, ImportValueKind::Time => preg_match('/\((\d+)\)/', $column->dataType, $match) === 1 ? (int) $match[1] : 0,
            default => null,
        };
    }

    protected function importIsTransactional(TableReference $table): bool
    {
        $engine = $this->select('SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$this->databaseOf($table), $table->name])[0]['engine'] ?? null;

        if (! is_string($engine)) {
            return false;
        }

        // Two queries: a join of information_schema views reads every table on MariaDB.
        $transactions = $this->select('SELECT TRANSACTIONS AS t FROM information_schema.ENGINES WHERE ENGINE = ?', [$engine])[0]['t'] ?? null;

        return strtoupper((string) $transactions) === 'YES';
    }

    /**
     * MariaDB before 10.2 does not report generation expressions.
     */
    protected function importGeneratedColumns(TableReference $table, array $columns): array
    {
        $names = [];

        foreach ($this->select(
            'SELECT COLUMN_NAME AS name, EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [$this->databaseOf($table), $table->name],
        ) as $row) {
            if (preg_match('/\b(VIRTUAL|STORED|PERSISTENT)\b/i', (string) $row['extra']) === 1) {
                $names[] = (string) $row['name'];
            }
        }

        return $names;
    }

    public function importColumnType(DetectedField $field): string
    {
        return match ($field->type) {
            DetectedType::Integer => match (true) {
                $field->digits <= 18 => 'bigint',
                $field->digits <= 65 => sprintf('decimal(%d,0)', $field->digits),
                default => 'longtext',
            },
            DetectedType::Decimal => $field->digits + 4 <= 65 && $field->scale <= 30 ? sprintf('decimal(%d,%d)', $field->digits + 4, $field->scale) : 'longtext',
            DetectedType::Boolean => 'tinyint(1)',
            DetectedType::Date => 'date',
            DetectedType::DateTime => match (true) {
                $field->scale === 0 => 'datetime',
                $field->scale <= 6 => sprintf('datetime(%d)', $field->scale),
                default => 'longtext',
            },
            DetectedType::Text => $field->maxLength <= 100 ? 'varchar(255)' : 'longtext',
            DetectedType::Binary => 'longblob',
        };
    }

    protected function openImport(ImportWrite $write, QueryOptions $options): void
    {
        $settings = $this->firstRow('SELECT @@SESSION.sql_mode, @@SESSION.innodb_lock_wait_timeout, @@max_allowed_packet') ?? [];
        $this->settingsBeforeImport = [(string) ($settings[0] ?? ''), (int) ($settings[1] ?? 50)];
        // Room for the statement around the values.
        $this->importPacketLimit = max(1024, (int) ($settings[2] ?? 1048576) - 65536);
        $this->beginStatement($options);
        // Zero dates are kept: exports of these servers have them.
        $this->pdo()->exec(sprintf(
            "SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO', innodb_lock_wait_timeout = %d",
            max(1, min($options->timeoutSeconds, 1073741824)),
        ));
        $this->pdo()->exec('START TRANSACTION');
    }

    protected function closeImport(QueryOptions $options): void
    {
        $this->endStatement($options, true);
        $settings = $this->settingsBeforeImport;
        $this->settingsBeforeImport = null;

        if ($settings !== null) {
            $pdo = $this->pdo();
            $pdo->exec(sprintf('SET SESSION sql_mode = %s, innodb_lock_wait_timeout = %d, @dbs_import_duplicates = NULL', $pdo->quote($settings[0]), $settings[1]));
        }
    }

    protected function writeRows(ImportWrite $write, array $rows): ImportBatchResult
    {
        $chunks = [];
        $chunk = [];
        $bytes = 0;

        foreach ($rows as $row) {
            $size = 4;

            foreach ($row as $value) {
                $size += self::literalBytes($value);
            }

            if ($size > $this->importPacketLimit) {
                throw new RowRejectedException(sprintf(
                    'The row is larger than the server accepts in one statement (max_allowed_packet, %s bytes).',
                    number_format($this->importPacketLimit + 65536),
                ));
            }

            if ($chunk !== [] && $bytes + $size > $this->importPacketLimit) {
                $chunks[] = $chunk;
                $chunk = [];
                $bytes = 0;
            }

            $chunk[] = $row;
            $bytes += $size;
        }

        $chunks[] = $chunk;
        $inserted = $updated = $kept = 0;

        foreach ($chunks as $part) {
            $result = $this->writeChunk($write, $part);
            $inserted += $result->inserted;
            $updated += $result->updated;
            $kept += $result->kept;
        }

        return new ImportBatchResult($inserted, $updated, $kept);
    }

    /**
     * @param  non-empty-list<list<string|int|bool|RawBytes|MissingValue|null>>  $rows
     *
     * @throws PDOException
     */
    private function writeChunk(ImportWrite $write, array $rows): ImportBatchResult
    {
        // Bytes keep the binary character set, whatever the connection's is.
        [$values, $bindings] = $this->importValues($rows, static fn (mixed $value): string => $value instanceof RawBytes ? '_binary ?' : '?');
        $sql = 'INSERT INTO '.$this->qualifiedTableName($write->table->table).' ('.$this->quotedImportColumns($write->columns).') VALUES '.$values;
        $count = count($rows);

        if ($write->duplicates === DuplicateAction::Report) {
            return new ImportBatchResult($this->runImportStatement($sql, $bindings)->rowCount(), 0, 0);
        }

        $first = $this->quoteIdentifier(self::importKey($write)[0]);

        if ($write->duplicates === DuplicateAction::Keep) {
            // An update that changes nothing counts no row.
            $inserted = $this->runImportStatement($sql.' ON DUPLICATE KEY UPDATE '.$first.' = '.$first, $bindings)->rowCount();

            return new ImportBatchResult($inserted, 0, $count - $inserted);
        }

        // Affected rows cannot tell an insert from an update that changed nothing: the
        // duplicates are counted as they are met.
        $sets = [sprintf('%1$s = IF((@dbs_import_duplicates := @dbs_import_duplicates + 1) > 0, %1$s, %1$s)', $first)];

        foreach (self::importUpdatedColumns($write) as $column) {
            $quoted = $this->quoteIdentifier($column);
            $sets[] = $quoted.' = VALUES('.$quoted.')';
        }

        $this->pdo()->exec('SET @dbs_import_duplicates = 0');
        $this->runImportStatement($sql.' ON DUPLICATE KEY UPDATE '.implode(', ', $sets), $bindings);
        $duplicates = (int) ($this->firstRow('SELECT @dbs_import_duplicates')[0] ?? 0);

        return new ImportBatchResult($count - $duplicates, $duplicates, 0);
    }

    protected function isRowRejection(PDOException $exception): bool
    {
        $state = (string) ($exception->errorInfo[0] ?? '');
        $code = (int) ($exception->errorInfo[1] ?? 0);

        // Lock wait timeout, deadlock: the server's, not the row's.
        if (in_array($code, [1205, 1213], true) || $this->isTimeout($exception) || $this->isConnectionLost($exception)) {
            return false;
        }

        return str_starts_with($state, '22') || str_starts_with($state, '23') || $state === '45000'
            || in_array($code, [1048, 1264, 1265, 1292, 1364, 1366, 1406, 1452], true);
    }

    /**
     * Bytes of a value in the statement: the driver writes values as escaped literals.
     */
    private static function literalBytes(string|int|bool|RawBytes|MissingValue|null $value): int
    {
        $text = match (true) {
            $value instanceof RawBytes => $value->bytes,
            is_string($value) => $value,
            default => null,
        };

        if ($text === null) {
            return 24;
        }

        return strlen($text) + (int) preg_match_all('/[\x00\n\r\\\\\'"\x1a]/', $text) + 12;
    }
}
