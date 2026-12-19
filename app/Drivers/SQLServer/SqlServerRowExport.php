<?php

declare(strict_types=1);

namespace App\Drivers\SQLServer;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\ExportRowStream;
use App\Data\Database\Export\RawBytes;
use App\Data\Database\Export\TableStructure;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\QueryOptions;
use App\Drivers\Pdo\ExportText;
use App\Exceptions\Database\QueryExecutionException;
use App\Exceptions\Export\ExportFailedException;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Exports on SQL Server: forward-only reads, in a SNAPSHOT transaction where the
 * database allows it. SQL files are GO batches that SQL Server Management Studio,
 * sqlcmd and this application's SQL file runner all read.
 */
trait SqlServerRowExport
{
    /** @var array<int, mixed> The current row of the export's result, bound per column. */
    private array $exportBound = [];

    private const NUMERIC_TYPES = ['int', 'bigint', 'smallint', 'tinyint', 'bit', 'decimal', 'numeric', 'money', 'smallmoney', 'float', 'real'];

    /**
     * SQL Server has no read-only transaction: the export's own reads are SELECTs built
     * here (query exports are refused). The snapshot starts with the first read of a
     * table's rows, so one is read now.
     */
    protected function openSnapshot(QueryOptions $options): void
    {
        $pdo = $this->pdo();
        $pdo->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, max(1, $options->timeoutSeconds));
        $state = $this->firstRow('SELECT snapshot_isolation_state FROM sys.databases WHERE database_id = DB_ID()')[0] ?? 0;

        if ((int) $state !== 1) {
            $this->exportWarnings[] = sprintf(
                'The database "%s" does not allow snapshot isolation, so the export read each table as it was when it was read: tables changed during the export may not match each other.',
                $this->currentDatabase,
            );

            return;
        }

        $pdo->exec('SET TRANSACTION ISOLATION LEVEL SNAPSHOT');
        $pdo->exec('BEGIN TRANSACTION');
        $table = $this->firstRow(
            "SELECT TOP (1) QUOTENAME(s.name) + '.' + QUOTENAME(t.name)
             FROM sys.tables t JOIN sys.schemas s ON s.schema_id = t.schema_id
             WHERE t.is_ms_shipped = 0 AND HAS_PERMS_BY_NAME(QUOTENAME(s.name) + '.' + QUOTENAME(t.name), 'OBJECT', 'SELECT') = 1
             ORDER BY t.object_id",
        )[0] ?? null;

        if (is_string($table)) {
            $this->firstRow('SELECT COUNT(*) FROM (SELECT TOP (1) 1 AS one FROM '.$table.') AS first_read');
        }
    }

    protected function closeSnapshot(QueryOptions $options): void
    {
        $pdo = $this->pdo();

        if ((int) ($this->firstRow('SELECT @@TRANCOUNT')[0] ?? 0) > 0) {
            $pdo->exec('ROLLBACK');
        }

        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }

    /**
     * A user's statement would run with the export's rights to write: refused (spec §2).
     */
    public function streamQuery(string $sql): ExportRowStream
    {
        throw new ExportFailedException('query_export_unsupported', 'SQL Server cannot run a statement in read-only mode, so query results cannot be exported. Export the tables instead.');
    }

    /**
     * Binary columns are fetched as bytes (the connection encoding is UTF-8).
     */
    protected function openStream(string $sql, array $bindings): PDOStatement
    {
        $statement = parent::openStream($sql, $bindings);
        $count = $statement->columnCount();
        $this->exportBound = array_fill(0, $count, null);

        foreach ($this->resultColumns($statement, $count) as $index => $column) {
            $binary = in_array($column->nativeType, self::BINARY_TYPES, true);
            $statement->bindColumn($index + 1, $this->exportBound[$index], PDO::PARAM_STR, 0, $binary ? PDO::SQLSRV_ENCODING_BINARY : PDO::SQLSRV_ENCODING_UTF8);
        }

        return $statement;
    }

    protected function nextRow(PDOStatement $statement): ?array
    {
        return $statement->fetch(PDO::FETCH_BOUND) === false ? null : array_values($this->exportBound);
    }

    protected function exportColumn(string $name, ?string $resultType, ?string $declaredType): ExportColumn
    {
        return new ExportColumn(
            $name,
            $declaredType ?? $resultType,
            binary: in_array($resultType, self::BINARY_TYPES, true),
            numeric: in_array($resultType, self::NUMERIC_TYPES, true),
        );
    }

    /**
     * The keys are written as literals: a request holds up to 5,000 of them and SQL Server
     * takes at most 2,100 parameters. T-SQL has no (a, b) IN ((…), (…)), so composite
     * keys are matched one by one.
     */
    protected function keysCondition(array $keys, array $types, array &$bindings): string
    {
        $names = array_map('strval', array_keys($keys[0]));
        $this->assertKnownColumns($names, array_map('strval', array_keys($types)));
        $quoted = array_map(fn (string $name): string => $this->comparedColumn($name, $types[$name]), $names);

        if (count($names) === 1) {
            return $quoted[0].' IN ('.implode(', ', array_map(fn (array $key): string => $this->keyLiteral($key[$names[0]], $types[$names[0]]), $keys)).')';
        }

        return '('.implode(' OR ', array_map(
            fn (array $key): string => '('.implode(' AND ', array_map(fn (string $name, string $column): string => $column.' = '.$this->keyLiteral($key[$name], $types[$name]), $names, $quoted)).')',
            $keys,
        )).')';
    }

    /**
     * A key value as a literal. datetime and smalldatetime text goes through datetime2,
     * which reads ISO dates the same under every DATEFORMAT (see rowChangeValue()).
     */
    private function keyLiteral(bool|int|float|string|null $value, string $type): string
    {
        $type = strtolower($type);

        return is_string($value) && ($type === 'datetime' || $type === 'smalldatetime')
            ? sprintf('CAST(CAST(%s AS datetime2(7)) AS %s)', $this->literal($value), $type)
            : $this->literal($value);
    }

    /**
     * Integers as numbers, as the other engines give them; every other value as the text
     * SQL Server sends.
     */
    protected function exportValue(mixed $value, ExportColumn $column, PDOStatement $statement, int $index): bool|int|float|string|RawBytes|null
    {
        if (is_string($value) && in_array(strtolower((string) $column->nativeType), ['int', 'bigint', 'smallint', 'tinyint'], true) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return parent::exportValue($value, $column, $statement, $index);
    }

    /**
     * Numbers are written bare. Text is written as N'…'; datetime and smalldatetime with a T, which reads the same
     * whatever the session's DATEFORMAT.
     */
    public function exportLiteral(bool|int|float|string|RawBytes|null $value, ExportColumn $column): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $value ? '1' : '0',
            is_int($value) => (string) $value,
            $value instanceof RawBytes => '0x'.bin2hex($value->bytes),
            // Every value of a numeric column is written as a number (SQL Server sends -.5 and
            // 1.5E+300): one quoted value would make the whole VALUES column text.
            is_string($value) && $column->numeric && preg_match('/^-?(\d+\.?\d*|\.\d+)(E[+-]?\d+)?$/i', $value) === 1 => $value,
            is_string($value) && in_array(strtolower((string) $column->nativeType), ['datetime', 'smalldatetime'], true) && preg_match('/^\d{4}-\d\d-\d\d \d/', $value) === 1 => "'".substr_replace($value, 'T', 10, 1)."'",
            default => "N'".str_replace("'", "''", (string) $value)."'",
        };
    }

    public function exportScriptFrame(bool $forQuery = false): array
    {
        // Computed columns, filtered indexes and xml need these (the ODBC defaults).
        return ['header' => ['SET ANSI_NULLS ON', 'SET QUOTED_IDENTIFIER ON'], 'footer' => []];
    }

    /**
     * The table as CREATE TABLE (columns, identity, defaults, checks, comments), its keys
     * and indexes after the rows, then its foreign keys.
     */
    public function tableStructure(TableReference $table): TableStructure
    {
        try {
            return $this->readStructure($table);
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }
    }

    private function readStructure(TableReference $table): TableStructure
    {
        $schema = $table->schema ?? $this->currentSchema;
        $db = $this->databaseOf($table);
        $target = $this->quoteIdentifier($schema).'.'.$this->quoteIdentifier($table->name);
        $object = $this->select(
            "SELECT o.object_id, o.type, CAST(DATABASEPROPERTYEX(DB_NAME(DB_ID(?)), 'Collation') AS nvarchar(128)) AS collation,
                    CAST(ep.value AS nvarchar(4000)) AS comment
             FROM {$db}.sys.objects o
             JOIN {$db}.sys.schemas s ON s.schema_id = o.schema_id
             LEFT JOIN {$db}.sys.extended_properties ep ON ep.class = 1 AND ep.major_id = o.object_id AND ep.minor_id = 0 AND ep.name = N'MS_Description'
             WHERE s.name = ? AND o.name = ? AND o.type IN ('U', 'V')",
            [$table->database ?? $this->currentDatabase, $schema, $table->name],
        )[0] ?? throw new QueryExecutionException(sprintf('Table "%s" does not exist.', $table->name));
        $id = (int) $object['object_id'];
        $columns = $this->select(
            "SELECT c.column_id, c.name, t.name AS type_name, t.is_user_defined, c.max_length, c.precision, c.scale, c.is_nullable,
                    c.is_identity, c.is_computed, c.is_rowguidcol, c.collation_name,
                    CAST(ic.seed_value AS nvarchar(40)) AS seed, CAST(ic.increment_value AS nvarchar(40)) AS increment, CAST(ic.last_value AS nvarchar(40)) AS last_value,
                    cc.definition AS computed, cc.is_persisted, dc.name AS default_name, dc.definition AS default_definition,
                    CAST(ep.value AS nvarchar(4000)) AS comment
             FROM {$db}.sys.columns c
             JOIN {$db}.sys.types t ON t.user_type_id = c.user_type_id
             LEFT JOIN {$db}.sys.identity_columns ic ON ic.object_id = c.object_id AND ic.column_id = c.column_id
             LEFT JOIN {$db}.sys.computed_columns cc ON cc.object_id = c.object_id AND cc.column_id = c.column_id
             LEFT JOIN {$db}.sys.default_constraints dc ON dc.parent_object_id = c.object_id AND dc.parent_column_id = c.column_id
             LEFT JOIN {$db}.sys.extended_properties ep ON ep.class = 1 AND ep.major_id = c.object_id AND ep.minor_id = c.column_id AND ep.name = N'MS_Description'
             WHERE c.object_id = ?
             ORDER BY c.column_id",
            [$id],
        );
        $insertColumns = array_values(array_map(
            static fn (array $column): string => (string) $column['name'],
            array_filter($columns, static fn (array $column): bool => (int) $column['is_computed'] === 0 && $column['type_name'] !== 'timestamp'),
        ));

        if (trim((string) $object['type']) === 'V') {
            return new TableStructure($target, $insertColumns, omitted: [ExportText::view($table->name)]);
        }

        $lines = $comments = $omitted = $counters = [];
        $identity = null;

        if (is_string($object['comment'])) {
            $comments[] = $this->describeStatement($schema, $table->name, null, $object['comment']);
        }

        foreach ($columns as $column) {
            $name = (string) $column['name'];
            $typeName = (string) $column['type_name'];
            $line = '    '.$this->quoteIdentifier($name).' ';

            if ((int) $column['is_computed'] === 1) {
                $lines[] = $line.'AS '.$column['computed'].((int) $column['is_persisted'] === 1 ? ' PERSISTED'.((int) $column['is_nullable'] === 0 ? ' NOT NULL' : '') : '');

                continue;
            }

            if ((int) $column['is_user_defined'] === 1) {
                $omitted[] = sprintf('The column "%s" of "%s" has the type %s, which is not in the file.', $name, $table->name, $typeName);
                $type = $this->quoteIdentifier($typeName);
            } else {
                $type = $typeName === 'timestamp' ? 'rowversion' : $this->describeType($typeName, (int) $column['max_length'], (int) $column['precision'], (int) $column['scale'])[0];
            }

            $line .= $type;

            if (is_string($column['collation_name']) && $column['collation_name'] !== $object['collation']) {
                $line .= ' COLLATE '.$column['collation_name'];
            }

            if ((int) $column['is_identity'] === 1) {
                $line .= sprintf(' IDENTITY(%s, %s)', $column['seed'], $column['increment']);
                $identity = ['column' => $name, 'on' => 'SET IDENTITY_INSERT '.$target.' ON', 'off' => 'SET IDENTITY_INSERT '.$target.' OFF'];
                $counters = $this->identityCounters($target, $column['last_value'], $column['increment']);
            }

            $line .= ((int) $column['is_rowguidcol'] === 1 ? ' ROWGUIDCOL' : '').((int) $column['is_nullable'] === 1 ? ' NULL' : ' NOT NULL');

            if (is_string($column['default_definition'])) {
                $line .= ' CONSTRAINT '.$this->quoteIdentifier((string) $column['default_name']).' DEFAULT '.$column['default_definition'];
            }

            $lines[] = $line;

            if (is_string($column['comment'])) {
                $comments[] = $this->describeStatement($schema, $table->name, $name, $column['comment']);
            }
        }

        foreach ($this->select("SELECT name, definition, is_disabled FROM {$db}.sys.check_constraints WHERE parent_object_id = ? ORDER BY name", [$id]) as $check) {
            if ((int) $check['is_disabled'] === 1) {
                $omitted[] = sprintf('The disabled check "%s" of "%s" is not in the file.', $check['name'], $table->name);

                continue;
            }

            $lines[] = '    CONSTRAINT '.$this->quoteIdentifier((string) $check['name']).' CHECK '.$check['definition'];
        }

        [$indexes, $indexOmitted] = $this->exportIndexes($db, $id, $target, $table->name);
        [$references, $dropReferences] = $this->exportForeignKeys($db, $id, $target);

        return new TableStructure(
            $target,
            $insertColumns,
            dropReferences: $dropReferences,
            drop: ['DROP TABLE IF EXISTS '.$target],
            create: ['CREATE TABLE '.$target." (\n".implode(",\n", $lines)."\n)", ...$comments],
            counters: $counters,
            indexes: $indexes,
            references: $references,
            omitted: [...$omitted, ...$indexOmitted, ...ExportText::triggers($table->name, $this->getTriggers($table->database ?? $this->currentDatabase, $schema))],
            identityInsert: $identity,
        );
    }

    /**
     * Puts the identity where the source's is. RESEED n makes the next value n + increment
     * once the table has had rows, n before that.
     *
     * @return list<string>
     */
    private function identityCounters(string $target, mixed $last, mixed $increment): array
    {
        if (! is_string($last) || ! is_numeric($last) || ! is_numeric($increment) || abs((float) $last) + abs((float) $increment) >= 2 ** 62) {
            return [];
        }

        $name = "N'".str_replace("'", "''", $target)."'";

        return [sprintf(
            'IF EXISTS (SELECT 1 FROM %1$s) DBCC CHECKIDENT (%2$s, RESEED, %3$d) WITH NO_INFOMSGS ELSE DBCC CHECKIDENT (%2$s, RESEED, %4$d) WITH NO_INFOMSGS',
            $target,
            $name,
            (int) $last,
            (int) $last + (int) $increment,
        )];
    }

    /**
     * Primary keys, unique constraints and clustered / nonclustered indexes.
     *
     * @return array{list<string>, list<string>} The statements, and what is left out.
     */
    private function exportIndexes(string $db, int $id, string $target, string $table): array
    {
        $statements = $omitted = [];
        $rows = $this->select(
            "SELECT i.index_id, i.name, i.type, i.type_desc, i.is_unique, i.is_primary_key, i.is_unique_constraint, i.filter_definition,
                    (SELECT STRING_AGG(QUOTENAME(c.name) + CASE WHEN ic.is_descending_key = 1 THEN ' DESC' ELSE ' ASC' END, ', ') WITHIN GROUP (ORDER BY ic.key_ordinal)
                     FROM {$db}.sys.index_columns ic JOIN {$db}.sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
                     WHERE ic.object_id = i.object_id AND ic.index_id = i.index_id AND ic.is_included_column = 0 AND ic.key_ordinal > 0) AS key_columns,
                    (SELECT STRING_AGG(QUOTENAME(c.name), ', ') WITHIN GROUP (ORDER BY ic.index_column_id)
                     FROM {$db}.sys.index_columns ic JOIN {$db}.sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
                     WHERE ic.object_id = i.object_id AND ic.index_id = i.index_id AND ic.is_included_column = 1) AS included
             FROM {$db}.sys.indexes i
             WHERE i.object_id = ? AND i.type > 0 AND i.is_hypothetical = 0
             ORDER BY i.index_id",
            [$id],
        );

        foreach ($rows as $index) {
            $name = $this->quoteIdentifier((string) $index['name']);
            $kind = (string) $index['type_desc'];

            if (! in_array((int) $index['type'], [1, 2], true)) {
                $omitted[] = sprintf('The %s index "%s" of "%s" is not in the file.', strtolower(str_replace('_', ' ', $kind)), $index['name'], $table);

                continue;
            }

            $statements[] = match (true) {
                (int) $index['is_primary_key'] === 1 => sprintf('ALTER TABLE %s ADD CONSTRAINT %s PRIMARY KEY %s (%s)', $target, $name, $kind, $index['key_columns']),
                (int) $index['is_unique_constraint'] === 1 => sprintf('ALTER TABLE %s ADD CONSTRAINT %s UNIQUE %s (%s)', $target, $name, $kind, $index['key_columns']),
                default => sprintf('CREATE %s%s INDEX %s ON %s (%s)', (int) $index['is_unique'] === 1 ? 'UNIQUE ' : '', $kind, $name, $target, $index['key_columns'])
                    .(is_string($index['included']) && $index['included'] !== '' ? ' INCLUDE ('.$index['included'].')' : '')
                    .(is_string($index['filter_definition']) ? ' WHERE '.$index['filter_definition'] : ''),
            };
        }

        return [$statements, $omitted];
    }

    /**
     * @return array{list<string>, list<string>} The foreign keys, and what drops them first.
     */
    private function exportForeignKeys(string $db, int $id, string $target): array
    {
        $add = $drop = [];
        $rows = $this->select(
            "SELECT fk.name, fk.is_disabled, fk.delete_referential_action_desc AS on_delete, fk.update_referential_action_desc AS on_update,
                    QUOTENAME(rs.name) + '.' + QUOTENAME(rt.name) AS referenced,
                    STRING_AGG(QUOTENAME(pc.name), ', ') WITHIN GROUP (ORDER BY fkc.constraint_column_id) AS columns,
                    STRING_AGG(QUOTENAME(rc.name), ', ') WITHIN GROUP (ORDER BY fkc.constraint_column_id) AS referenced_columns
             FROM {$db}.sys.foreign_keys fk
             JOIN {$db}.sys.tables rt ON rt.object_id = fk.referenced_object_id
             JOIN {$db}.sys.schemas rs ON rs.schema_id = rt.schema_id
             JOIN {$db}.sys.foreign_key_columns fkc ON fkc.constraint_object_id = fk.object_id
             JOIN {$db}.sys.columns pc ON pc.object_id = fkc.parent_object_id AND pc.column_id = fkc.parent_column_id
             JOIN {$db}.sys.columns rc ON rc.object_id = fkc.referenced_object_id AND rc.column_id = fkc.referenced_column_id
             WHERE fk.parent_object_id = ?
             GROUP BY fk.name, fk.is_disabled, fk.delete_referential_action_desc, fk.update_referential_action_desc, rs.name, rt.name
             ORDER BY fk.name",
            [$id],
        );

        foreach ($rows as $key) {
            $name = $this->quoteIdentifier((string) $key['name']);
            $add[] = sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s (%s) ON DELETE %s ON UPDATE %s',
                $target,
                $name,
                $key['columns'],
                $key['referenced'],
                $key['referenced_columns'],
                str_replace('_', ' ', (string) $key['on_delete']),
                str_replace('_', ' ', (string) $key['on_update']),
            );

            if ((int) $key['is_disabled'] === 1) {
                $add[] = sprintf('ALTER TABLE %s NOCHECK CONSTRAINT %s', $target, $name);
            }

            $drop[] = sprintf("IF OBJECT_ID(N'%s', N'U') IS NOT NULL ALTER TABLE %s DROP CONSTRAINT IF EXISTS %s", str_replace("'", "''", $target), $target, $name);
        }

        return [$add, $drop];
    }

    private function describeStatement(string $schema, string $table, ?string $column, string $comment): string
    {
        $text = static fn (string $value): string => "N'".str_replace("'", "''", $value)."'";

        return sprintf(
            "EXEC sys.sp_addextendedproperty @name = N'MS_Description', @value = %s, @level0type = N'SCHEMA', @level0name = %s, @level1type = N'TABLE', @level1name = %s%s",
            $text($comment),
            $text($schema),
            $text($table),
            $column === null ? '' : ", @level2type = N'COLUMN', @level2name = ".$text($column),
        );
    }
}
