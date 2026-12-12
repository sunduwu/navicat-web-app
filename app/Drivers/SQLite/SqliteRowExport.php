<?php

declare(strict_types=1);

namespace App\Drivers\SQLite;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\ExportRowStream;
use App\Data\Database\Export\RawBytes;
use App\Data\Database\Export\TableStructure;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\QueryOptions;
use App\Drivers\Pdo\ExportText;
use PDOStatement;

/**
 * Exports on SQLite: a read transaction under PRAGMA query_only. Any column can hold any
 * type, so each value's own storage class decides.
 */
trait SqliteRowExport
{
    protected function openSnapshot(QueryOptions $options): void
    {
        $this->beginStatement($options);
        $this->pdo()->exec('BEGIN');
        // A deferred transaction starts with its first read.
        $this->firstRow('SELECT COUNT(*) FROM sqlite_master');
    }

    protected function closeSnapshot(QueryOptions $options): void
    {
        $this->endStatement($options, true);
    }

    public function streamQuery(string $sql): ExportRowStream
    {
        SqliteStatementGuard::assertAllowed($sql);

        return parent::streamQuery($sql);
    }

    /**
     * An OR chain of thousands of keys would pass the limit on expression depth.
     */
    protected function keyRowsPrefix(): string
    {
        return 'VALUES ';
    }

    protected function exportColumn(string $name, ?string $resultType, ?string $declaredType): ExportColumn
    {
        return new ExportColumn($name, $declaredType ?? $resultType);
    }

    protected function exportValue(mixed $value, ExportColumn $column, PDOStatement $statement, int $index): bool|int|float|string|RawBytes|null
    {
        if (is_string($value)) {
            // Describes the current row's value, not the column.
            $meta = $statement->getColumnMeta($index);

            if (in_array('blob', (array) ($meta['flags'] ?? []), true)) {
                return new RawBytes($value);
            }
        }

        return parent::exportValue($value, $column, $statement, $index);
    }

    public function exportLiteral(bool|int|float|string|RawBytes|null $value, ExportColumn $column): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $value ? '1' : '0',
            // Written out, the smallest integer would be read as a real number.
            $value === PHP_INT_MIN => '(-9223372036854775807 - 1)',
            is_int($value) => (string) $value,
            is_float($value) => is_finite($value) ? (string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION) : ($value > 0 ? '9e999' : '-9e999'),
            $value instanceof RawBytes => "X'".bin2hex($value->bytes)."'",
            str_contains($value, "\0") => "CAST(X'".bin2hex($value)."' AS TEXT)",
            default => "'".str_replace("'", "''", $value)."'",
        };
    }

    public function tableStructure(TableReference $table): TableStructure
    {
        $database = $this->databaseOf($table);
        $master = $this->qualifiedMaster($database);
        $target = $this->quoteIdentifier($table->name);
        $columns = array_map(
            static fn (array $row): string => (string) $row['name'],
            $this->select('SELECT name FROM pragma_table_xinfo(?, ?) WHERE hidden = 0 ORDER BY cid', [$table->name, $database]),
        );

        if ($this->isShadowTable($table->name, $database)) {
            return new TableStructure($target, [], omitted: [sprintf('"%s" belongs to a virtual table, which creates and fills it: it is not in the file.', $table->name)]);
        }

        $create = [];
        $indexes = [];

        foreach ($this->select("SELECT type, sql FROM {$master} WHERE tbl_name = ? AND type IN ('table', 'index') AND sql IS NOT NULL ORDER BY rowid", [$table->name]) as $row) {
            $row['type'] === 'table' ? $create[] = (string) $row['sql'] : $indexes[] = (string) $row['sql'];
        }

        if ($create === []) {
            return new TableStructure($target, $columns, omitted: [ExportText::view($table->name)]);
        }

        $counters = $this->sequenceStatements($table, $database, $master);

        return new TableStructure(
            $target,
            $columns,
            drop: ['DROP TABLE IF EXISTS '.$target],
            create: $create,
            counters: $counters,
            // SQLite also looks at the highest id in the table.
            dataCounters: $counters,
            indexes: $indexes,
            omitted: ExportText::triggers($table->name, $this->getTriggers($database)),
        );
    }

    /**
     * A table a virtual table (full-text search, R-tree) keeps its content in. SQLite
     * tells them apart from 3.37 on.
     */
    private function isShadowTable(string $name, string $database): bool
    {
        $version = $this->firstRow('SELECT sqlite_version()')[0] ?? '';

        return is_string($version) && version_compare($version, '3.37', '>=')
            && $this->select("SELECT 1 FROM pragma_table_list WHERE schema = ? AND name = ? AND type = 'shadow'", [$database, $name]) !== [];
    }

    /**
     * AUTOINCREMENT remembers the highest id ever given out, also of deleted rows.
     *
     * @return list<string>
     */
    private function sequenceStatements(TableReference $table, string $database, string $master): array
    {
        if ($this->select("SELECT 1 FROM {$master} WHERE name = 'sqlite_sequence'") === []) {
            return [];
        }

        $rows = $this->select('SELECT seq FROM '.$this->quoteIdentifier($database).'.sqlite_sequence WHERE name = ?', [$table->name]);

        if ($rows === [] || ! is_numeric($rows[0]['seq'])) {
            return [];
        }

        $name = "'".str_replace("'", "''", $table->name)."'";

        return [
            'DELETE FROM sqlite_sequence WHERE name = '.$name,
            sprintf('INSERT INTO sqlite_sequence (name, seq) VALUES (%s, %d)', $name, (int) $rows[0]['seq']),
        ];
    }

    /**
     * One transaction: without it every INSERT waits for the disk. The PRAGMA does
     * nothing inside one.
     */
    public function exportScriptFrame(bool $forQuery = false): array
    {
        return [
            'header' => ['PRAGMA foreign_keys = OFF', 'BEGIN'],
            'footer' => ['COMMIT', 'PRAGMA foreign_keys = ON'],
        ];
    }
}
