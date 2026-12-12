<?php

declare(strict_types=1);

namespace App\Drivers\MySQL;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\RawBytes;
use App\Data\Database\Export\TableStructure;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\QueryOptions;
use App\Drivers\Pdo\ExportText;
use App\Drivers\Pdo\PdoValueConverter;
use App\Exceptions\Export\ExportFailedException;
use PDOException;
use PDOStatement;

/**
 * Exports on MySQL and MariaDB: one unbuffered result in a consistent snapshot (InnoDB;
 * other storage engines have none). READ ONLY for the session too, because a procedure
 * can COMMIT the transaction it was called in.
 */
trait MySqlRowExport
{
    private ?string $exportSession = null;

    /** @var array{string, string, int}|null sql_mode, time zone and quoting before the export. */
    private ?array $settingsBeforeExport = null;

    /** The session reads in UTC, for a script of tables. */
    private bool $exportsInUtc = false;

    protected function openSnapshot(QueryOptions $options): void
    {
        $this->exportSession = $this->sessionId();
        $settings = $this->firstRow('SELECT @@SESSION.sql_mode, @@SESSION.time_zone, @@SESSION.sql_quote_show_create') ?? [];
        $this->settingsBeforeExport = [(string) ($settings[0] ?? ''), (string) ($settings[1] ?? 'SYSTEM'), (int) ($settings[2] ?? 1)];
        $this->beginStatement($options);
        $this->pdo()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->pdo()->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    }

    protected function closeSnapshot(QueryOptions $options): void
    {
        $this->endStatement($options, true);
        $this->exportsInUtc = false;

        if ($this->settingsBeforeExport !== null) {
            [$mode, $zone, $quoting] = $this->settingsBeforeExport;
            $this->settingsBeforeExport = null;
            $pdo = $this->pdo();
            $pdo->exec(sprintf('SET SESSION sql_mode = %s, time_zone = %s, sql_quote_show_create = %d', $pdo->quote($mode), $pdo->quote($zone), $quoting));
        }
    }

    /**
     * Closing an unbuffered result reads the rest of it, which can be the whole table:
     * a second session interrupts the statement first.
     */
    protected function closeStream(): void
    {
        $statement = $this->exportStatement;
        $this->exportStatement = null;

        if ($statement === null) {
            return;
        }

        if ($this->exportSession !== null && $this->config !== null) {
            $this->createPdo($this->config)->exec('KILL QUERY '.$this->exportSession);
        }

        try {
            $statement->closeCursor();
        } catch (PDOException $exception) {
            if (! $this->isTimeout($exception)) {
                throw $exception;
            }
        }
    }

    /**
     * A procedure may give several results: only the first would be in the file.
     */
    protected function finishStream(PDOStatement $statement): void
    {
        while ($statement->nextRowset()) {
            if ($statement->columnCount() > 0) {
                throw new ExportFailedException('several_results', 'The statement returns more than one result. Export one result at a time.');
            }
        }

        $statement->closeCursor();
        $this->exportStatement = null;
    }

    /**
     * mysqlnd does not say whether a string result is binary: without a table, values
     * that are not valid UTF-8 are taken for bytes.
     */
    protected function exportColumn(string $name, ?string $resultType, ?string $declaredType): ExportColumn
    {
        return new ExportColumn(
            $name,
            $declaredType ?? $resultType,
            binary: $declaredType !== null ? PdoValueConverter::isBinaryType($declaredType) : $resultType === 'geometry',
            numeric: in_array($resultType, ['tiny', 'short', 'int24', 'long', 'longlong', 'float', 'double', 'decimal', 'newdecimal', 'year'], true),
        );
    }

    public function exportLiteral(bool|int|float|string|RawBytes|null $value, ExportColumn $column): string
    {
        if (is_float($value)) {
            // With an exponent it is read as a double, not as a decimal.
            $text = (string) json_encode($value);

            return str_contains($text, 'e') ? $text : $text.'e0';
        }

        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $value ? '1' : '0',
            is_int($value) => (string) $value,
            $value instanceof RawBytes => "X'".bin2hex($value->bytes)."'",
            $column->numeric && ExportText::isPlainNumber($value) => $value,
            default => "'".strtr($value, ['\\' => '\\\\', "'" => "\\'", "\0" => '\\0', "\n" => '\\n', "\r" => '\\r', "\x1a" => '\\Z'])."'",
        };
    }

    public function tableStructure(TableReference $table): TableStructure
    {
        $target = $this->quoteIdentifier($table->name);
        $columns = [];

        foreach ($this->select(
            'SELECT COLUMN_NAME AS name, EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
            [$this->databaseOf($table), $table->name],
        ) as $row) {
            // MySQL 8 says DEFAULT_GENERATED for a default that is an expression.
            if (preg_match('/\b(VIRTUAL|STORED|PERSISTENT)\b/i', (string) $row['extra']) !== 1) {
                $columns[] = (string) $row['name'];
            }
        }

        $create = $this->select('SHOW CREATE TABLE '.$this->qualifiedTableName($table))[0]['Create Table'] ?? null;

        if (! is_string($create)) {
            return new TableStructure($target, $columns, omitted: [ExportText::view($table->name)]);
        }

        return new TableStructure(
            $target,
            $columns,
            drop: ['DROP TABLE IF EXISTS '.$target],
            create: [$create],
            omitted: ExportText::triggers($table->name, $this->getTriggers($this->databaseOf($table))),
        );
    }

    /**
     * Filters, searches and keys hold TIMESTAMP values as the user saw them, in the time
     * zone the session had. CONVERT_TZ gives NULL for a zero date.
     */
    protected function comparedColumn(string $name, string $type): string
    {
        $column = parent::comparedColumn($name, $type);

        return $this->exportsInUtc && $this->settingsBeforeExport !== null && stripos($type, 'timestamp') === 0
            ? sprintf("COALESCE(CONVERT_TZ(%s, '+00:00', %s), %s)", $column, $this->pdo()->quote($this->settingsBeforeExport[1]), $column)
            : $column;
    }

    /**
     * Like mysqldump: a known sql_mode for the escapes in strings, UTC for TIMESTAMP
     * columns, and no foreign key checks while the tables are filled.
     *
     * A query keeps its own sql_mode and time zone. Its file then says nothing about the
     * time zone: the values are the text the user saw.
     */
    public function exportScriptFrame(bool $forQuery = false): array
    {
        try {
            if (! $forQuery) {
                $this->pdo()->exec("SET SESSION sql_mode = '', time_zone = '+00:00', sql_quote_show_create = 1");
                $this->exportsInUtc = true;
            }
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }

        return [
            'header' => [
                'SET @dbs_sql_mode = @@SESSION.sql_mode, @dbs_time_zone = @@SESSION.time_zone, @dbs_foreign_key_checks = @@SESSION.foreign_key_checks',
                'SET @dbs_character_set_client = @@SESSION.character_set_client, @dbs_character_set_results = @@SESSION.character_set_results, @dbs_collation_connection = @@SESSION.collation_connection',
                'SET NAMES utf8mb4',
                "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO', ".($forQuery ? '' : "time_zone = '+00:00', ").'foreign_key_checks = 0',
            ],
            'footer' => [
                'SET SESSION sql_mode = @dbs_sql_mode, time_zone = @dbs_time_zone, foreign_key_checks = @dbs_foreign_key_checks',
                'SET SESSION character_set_client = @dbs_character_set_client, character_set_results = @dbs_character_set_results, collation_connection = @dbs_collation_connection',
            ],
        ];
    }
}
