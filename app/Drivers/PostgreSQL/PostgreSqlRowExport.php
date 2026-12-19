<?php

declare(strict_types=1);

namespace App\Drivers\PostgreSQL;

use App\Data\Database\Export\ExportColumn;
use App\Data\Database\Export\RawBytes;
use App\Data\Database\Export\TableStructure;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\QueryOptions;
use App\Drivers\Pdo\ExportText;
use App\Exceptions\Database\QueryExecutionException;
use App\Support\Sql\PdoPlaceholderEscaper;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Exports on PostgreSQL: a server-side cursor in a REPEATABLE READ, READ ONLY
 * transaction, which cannot be made writable once its snapshot exists.
 */
trait PostgreSqlRowExport
{
    /** Rows per FETCH; 0 when the statement could not be a cursor. */
    private int $exportBatch = 0;

    private int $exportBatchRows = 0;

    private int $exportBatchBytes = 0;

    /** The batch being read, after the first. */
    private ?PDOStatement $exportFetch = null;

    protected function openSnapshot(QueryOptions $options): void
    {
        $pdo = $this->pdo();
        $pdo->exec($this->snapshotBeginSql());
        $this->afterReadOnlyBegin($pdo);
        $pdo->exec('SET LOCAL statement_timeout = '.($options->timeoutSeconds * 1000));
        // Every digit of a float (the default only from PostgreSQL 12), unambiguous dates.
        $pdo->exec('SET LOCAL extra_float_digits = 3');
        $pdo->exec("SET LOCAL datestyle = 'ISO, YMD'");
        $pdo->exec("SET LOCAL intervalstyle = 'postgres'");
        $pdo->exec("SET LOCAL client_encoding = 'UTF8'");
        // The first query takes the snapshot.
        $this->firstRow('SELECT 1');
    }

    /** The statement that opens an export's snapshot. */
    protected function snapshotBeginSql(): string
    {
        return 'BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY';
    }

    /** Whether the primary key goes in CREATE TABLE (else it is added after the rows). */
    protected function primaryKeyInCreateTable(): bool
    {
        return false;
    }

    /** Whether a constraint of the table goes in the file (pg_constraint contype and definition). */
    protected function exportsConstraint(string $type, string $definition): bool
    {
        return true;
    }

    protected function closeSnapshot(QueryOptions $options): void
    {
        if ($this->pdo()->inTransaction()) {
            $this->pdo()->exec('ROLLBACK');
        }
    }

    protected function openStream(string $sql, array $bindings): PDOStatement
    {
        $pdo = $this->pdo();

        if ($bindings === []) {
            $sql = PdoPlaceholderEscaper::escape($sql);
        }

        $pdo->exec('SAVEPOINT dbstudio_probe');

        try {
            $declare = $pdo->prepare('DECLARE dbstudio_export NO SCROLL CURSOR FOR '.$sql);
            $this->bind($declare, $bindings);
            $declare->execute();
        } catch (PDOException) {
            // Not a query a cursor takes (SHOW, EXPLAIN), or an error the statement itself
            // reports better.
            $pdo->exec('ROLLBACK TO SAVEPOINT dbstudio_probe');
            $this->exportBatch = 0;

            return parent::openStream($sql, $bindings);
        }

        $this->exportBatch = 50;

        return $this->fetchBatch();
    }

    /**
     * libpq holds a whole batch in memory, so its size follows the size of the rows:
     * about 4 MB, at most 1,000 rows.
     */
    protected function nextRow(PDOStatement $statement): ?array
    {
        $row = ($this->exportFetch ?? $statement)->fetch(PDO::FETCH_NUM);

        if (! is_array($row) && $this->exportBatch > 0 && $this->exportBatchRows === $this->exportBatch) {
            $average = max(1, intdiv($this->exportBatchBytes, $this->exportBatchRows));
            $this->exportBatch = max(1, min(1000, intdiv(4194304, $average)));
            $this->exportFetch = $this->fetchBatch();
            $row = $this->exportFetch->fetch(PDO::FETCH_NUM);
        }

        if (! is_array($row)) {
            return null;
        }

        $this->exportBatchRows++;

        foreach ($row as $value) {
            $this->exportBatchBytes += match (true) {
                is_string($value) => strlen($value),
                is_resource($value) => fstat($value)['size'] ?? 0,
                default => 8,
            };
        }

        return $row;
    }

    protected function closeStream(): void
    {
        $isCursor = $this->exportStatement !== null && $this->exportBatch > 0;
        $this->exportFetch = null;
        $this->exportStatement = null;
        $this->exportBatch = 0;

        if ($isCursor && $this->pdo()->inTransaction()) {
            $this->pdo()->exec('CLOSE dbstudio_export');
        }
    }

    protected function exportColumn(string $name, ?string $resultType, ?string $declaredType): ExportColumn
    {
        return new ExportColumn(
            $name,
            $declaredType ?? $resultType,
            binary: $resultType === 'bytea',
            numeric: in_array($resultType, ['int2', 'int4', 'int8', 'float4', 'float8', 'numeric', 'oid'], true),
        );
    }

    /**
     * @throws PDOException
     */
    private function fetchBatch(): PDOStatement
    {
        $this->exportBatchRows = $this->exportBatchBytes = 0;
        $statement = $this->pdo()->prepare('FETCH FORWARD '.$this->exportBatch.' FROM dbstudio_export');
        $statement->execute();

        return $statement;
    }

    public function exportLiteral(bool|int|float|string|RawBytes|null $value, ExportColumn $column): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $value ? 'TRUE' : 'FALSE',
            is_int($value) => (string) $value,
            $value instanceof RawBytes => "'\\x".bin2hex($value->bytes)."'",
            is_string($value) && $column->numeric && ExportText::isPlainNumber($value) => $value,
            default => self::exportString((string) $value),
        };
    }

    /**
     * For standard_conforming_strings = on, which the script sets.
     */
    private static function exportString(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    /**
     * PostgreSQL has no SHOW CREATE TABLE: the parts come from the catalogue's own
     * pg_get_* functions. With an empty search path they name every schema.
     */
    public function tableStructure(TableReference $table): TableStructure
    {
        [$schema, $name] = $this->resolve($table);
        $target = $this->quoteIdentifier($schema).'.'.$this->quoteIdentifier($name);

        try {
            $path = $this->firstRow("SELECT current_setting('search_path')")[0] ?? '';
            $this->pdo()->exec("SET LOCAL search_path = ''");
            $structure = $this->readStructure($schema, $name, $target);
            $this->select("SELECT set_config('search_path', ?, true)", [is_string($path) ? $path : '']);

            return $structure;
        } catch (PDOException $exception) {
            throw $this->classifyStatementError($exception, null);
        }
    }

    private function readStructure(string $schema, string $name, string $target): TableStructure
    {
        $relation = $this->select(
            "SELECT c.oid::text AS oid, c.relkind AS kind, c.relpersistence AS persistence, c.relrowsecurity AS row_security, c.relacl IS NOT NULL AS has_acl,
                    obj_description(c.oid, 'pg_class') AS comment, EXISTS (SELECT 1 FROM pg_inherits i WHERE i.inhrelid = c.oid) AS inherits
             FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = ? AND c.relname = ?",
            [$schema, $name],
        )[0] ?? throw new QueryExecutionException(sprintf('Table "%s" does not exist.', $name));
        $oid = (string) $relation['oid'];
        $isTable = in_array($relation['kind'], ['r', 'p'], true);
        $sequences = $isTable ? $this->ownedSequences($oid) : [];
        $create = $lines = $insertColumns = $comments = $omitted = [];
        $overriding = false;

        if ($relation['comment'] !== null) {
            $comments[] = 'COMMENT ON TABLE '.$target.' IS '.self::exportString((string) $relation['comment']);
        }

        foreach ($this->exportedColumns($oid) as $column) {
            $columnName = (string) $column['name'];
            $quoted = $this->quoteIdentifier($columnName);
            $expression = (string) $column['expression'];
            $isGenerated = $column['generated'] !== '';
            $isIdentity = $column['identity'] !== '';
            $overriding = $overriding || $column['identity'] === 'a';

            if (! $isGenerated) {
                $insertColumns[] = $columnName;
            }

            $lines[] = '    '.$quoted.' '.$column['type']
                .($column['collation'] !== null ? ' COLLATE '.$column['collation'] : '')
                .match (true) {
                    $isGenerated => ' GENERATED ALWAYS AS ('.$expression.') '.($column['generated'] === 'v' ? 'VIRTUAL' : 'STORED'),
                    $isIdentity => ' GENERATED '.($column['identity'] === 'a' ? 'ALWAYS' : 'BY DEFAULT').' AS IDENTITY'.(isset($sequences[$columnName]) ? ' ('.$sequences[$columnName]['options'].')' : ''),
                    $expression !== '' => ' DEFAULT '.$expression,
                    default => '',
                }
            .($column['not_null'] === true ? ' NOT NULL' : '');

            if ($column['comment'] !== null) {
                $comments[] = 'COMMENT ON COLUMN '.$target.'.'.$quoted.' IS '.self::exportString((string) $column['comment']);
            }

            if ($column['custom_type'] === true) {
                $omitted[] = sprintf('The column "%s" of "%s" has the type %s, which is not in the file.', $columnName, $name, $column['type']);
            }

            if (is_string($column['foreign_sequence'])) {
                $omitted[] = sprintf('The column "%s" of "%s" takes its default from the sequence %s, which is not in the file.', $columnName, $name, $column['foreign_sequence']);
            }
        }

        if (! $isTable) {
            return new TableStructure($target, $insertColumns, omitted: [ExportText::view($name)]);
        }

        $indexes = $references = $dropReferences = $counters = $dataCounters = $owners = [];
        // A key to a partitioned table has a hidden copy per partition, on the same table.
        // One that a partition inherits has its parent on another table and belongs here.
        $hidden = $this->versionNum >= 110000 ? 'AND NOT EXISTS (SELECT 1 FROM pg_constraint p WHERE p.oid = c.conparentid AND p.conrelid = c.conrelid)' : '';

        foreach ($this->select("SELECT c.conname AS name, c.contype AS type, pg_get_constraintdef(c.oid) AS definition FROM pg_constraint c WHERE c.conrelid = ?::oid AND c.contype IN ('p', 'u', 'x', 'c', 'f') {$hidden} ORDER BY c.contype, c.conname", [$oid]) as $constraint) {
            if (! $this->exportsConstraint((string) $constraint['type'], (string) $constraint['definition'])) {
                continue;
            }

            $definition = 'CONSTRAINT '.$this->quoteIdentifier((string) $constraint['name']).' '.$constraint['definition'];

            if (($constraint['type'] === 'c' && ! str_contains((string) $constraint['definition'], 'NOT VALID'))
                || ($constraint['type'] === 'p' && $this->primaryKeyInCreateTable())) {
                $lines[] = '    '.$definition;
            } elseif ($constraint['type'] === 'f') {
                $references[] = 'ALTER TABLE '.$target.' ADD '.$definition;
                $dropReferences[] = 'ALTER TABLE IF EXISTS '.$target.' DROP CONSTRAINT IF EXISTS '.$this->quoteIdentifier((string) $constraint['name']);
            } else {
                $indexes[] = 'ALTER TABLE '.$target.' ADD '.$definition;
            }
        }

        foreach ($this->select('SELECT pg_get_indexdef(i.indexrelid) AS definition FROM pg_index i WHERE i.indrelid = ?::oid AND NOT EXISTS (SELECT 1 FROM pg_constraint c WHERE c.conindid = i.indexrelid AND c.conrelid = i.indrelid) ORDER BY i.indexrelid', [$oid]) as $index) {
            $indexes[] = (string) $index['definition'];
        }

        foreach ($sequences as $columnName => $sequence) {
            $owner = sprintf('%s.%s', $target, $this->quoteIdentifier((string) $columnName));

            if (! $sequence['identity']) {
                $create[] = 'CREATE SEQUENCE '.$sequence['name'].($sequence['type'] !== null ? ' AS '.$sequence['type'] : '').' '.$sequence['options'];
                $owners[] = 'ALTER SEQUENCE '.$sequence['name'].' OWNED BY '.$owner;
            }

            if ($sequence['last'] === null) {
                $omitted[] = sprintf('The last number given to the column "%s" of "%s" could not be read and is not in the file.', $columnName, $name);

                continue;
            }

            $serial = sprintf('pg_catalog.pg_get_serial_sequence(%s, %s)', self::exportString($target), self::exportString((string) $columnName));
            $counters[] = sprintf('SELECT pg_catalog.setval(%s, %s, %s)', $serial, $sequence['last'], $sequence['called'] ? 'true' : 'false');

            if ($sequence['called']) {
                // The table may have given out higher numbers already: never go back.
                $dataCounters[] = sprintf('SELECT pg_catalog.setval(%1$s, %2$s(pg_catalog.nextval(%1$s), %3$s))', $serial, $sequence['descending'] ? 'LEAST' : 'GREATEST', $sequence['last']);
            }
        }

        $create[] = 'CREATE '.($relation['persistence'] === 'u' ? 'UNLOGGED ' : '').'TABLE '.$target." (\n".implode(",\n", $lines)."\n)";

        if ($relation['kind'] === 'p') {
            $omitted[] = sprintf('"%s" is partitioned: the file creates one plain table with the rows of every partition.', $name);
        }

        if ($relation['inherits'] === true) {
            $omitted[] = sprintf('"%s" inherits from another table: the file creates it as a plain table.', $name);
        }

        if ($relation['row_security'] === true) {
            $omitted[] = sprintf('The row-level security of "%s" is not in the file.', $name);
        }

        if ($relation['has_acl'] === true) {
            $omitted[] = sprintf('The privileges on "%s" are not in the file.', $name);
        }

        return new TableStructure(
            $target,
            $insertColumns,
            $overriding,
            $dropReferences,
            ['DROP TABLE IF EXISTS '.$target],
            [...$create, ...$owners, ...$comments],
            $counters,
            $dataCounters,
            $indexes,
            $references,
            [...$omitted, ...ExportText::triggers($name, $this->getTriggers($this->currentDatabase, $schema))],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function exportedColumns(string $oid): array
    {
        $identity = $this->versionNum >= 100000 ? 'a.attidentity' : "''";
        $generated = $this->versionNum >= 120000 ? 'a.attgenerated' : "''";

        return $this->select(
            "SELECT a.attname AS name, format_type(a.atttypid, a.atttypmod) AS type, a.attnotnull AS not_null,
                    {$identity} AS identity, {$generated} AS generated,
                    pg_get_expr(d.adbin, d.adrelid) AS expression, col_description(a.attrelid, a.attnum) AS comment,
                    CASE WHEN a.attcollation <> 0 AND a.attcollation <> t.typcollation THEN quote_ident(cn.nspname) || '.' || quote_ident(co.collname) END AS collation,
                    COALESCE(el.typnamespace, t.typnamespace) <> 'pg_catalog'::regnamespace AS custom_type,
                    (SELECT s.oid::regclass::text FROM pg_depend dep JOIN pg_class s ON s.oid = dep.refobjid AND s.relkind = 'S'
                      WHERE dep.classid = 'pg_attrdef'::regclass AND dep.objid = d.oid AND dep.refclassid = 'pg_class'::regclass
                        AND NOT EXISTS (SELECT 1 FROM pg_depend own WHERE own.classid = 'pg_class'::regclass AND own.objid = s.oid
                                           AND own.refclassid = 'pg_class'::regclass AND own.refobjid = a.attrelid AND own.deptype IN ('a', 'i'))
                      LIMIT 1) AS foreign_sequence
             FROM pg_attribute a
             JOIN pg_type t ON t.oid = a.atttypid
             LEFT JOIN pg_type el ON el.oid = t.typelem AND t.typcategory = 'A'
             LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
             LEFT JOIN pg_collation co ON co.oid = a.attcollation
             LEFT JOIN pg_namespace cn ON cn.oid = co.collnamespace
             WHERE a.attrelid = ?::oid AND a.attnum > 0 AND NOT a.attisdropped
             ORDER BY a.attnum",
            [$oid],
        );
    }

    /**
     * The sequences behind serial and identity columns, by column.
     *
     * @return array<array-key, array{name: string, identity: bool, type: string|null, options: string, last: string|null, called: bool, descending: bool}>
     */
    private function ownedSequences(string $oid): array
    {
        $sequences = [];

        foreach ($this->select(
            "SELECT a.attname AS column_name, s.oid::text AS oid, quote_ident(n.nspname) || '.' || quote_ident(s.relname) AS name, d.deptype = 'i' AS is_identity,
                    has_sequence_privilege(s.oid, 'SELECT') AS readable
             FROM pg_depend d
             JOIN pg_class s ON s.oid = d.objid AND s.relkind = 'S'
             JOIN pg_namespace n ON n.oid = s.relnamespace
             JOIN pg_attribute a ON a.attrelid = d.refobjid AND a.attnum = d.refobjsubid
             WHERE d.classid = 'pg_class'::regclass AND d.refclassid = 'pg_class'::regclass AND d.refobjid = ?::oid AND d.deptype IN ('a', 'i')
             ORDER BY a.attnum",
            [$oid],
        ) as $row) {
            $name = (string) $row['name'];
            $state = $row['readable'] === true ? $this->select('SELECT * FROM '.$name)[0] ?? [] : [];
            // Before PostgreSQL 10 the settings are columns of the sequence itself.
            $settings = $this->versionNum >= 100000
                ? $this->select('SELECT format_type(seqtypid, NULL) AS type, seqstart AS start_value, seqincrement AS increment_by, seqmin AS min_value, seqmax AS max_value, seqcache AS cache_value, seqcycle AS is_cycled FROM pg_sequence WHERE seqrelid = ?::oid', [$row['oid']])[0] ?? []
                : $state;

            $sequences[(string) $row['column_name']] = [
                'name' => $name,
                'identity' => $row['is_identity'] === true,
                'type' => isset($settings['type']) ? (string) $settings['type'] : null,
                'options' => $settings === [] ? '' : sprintf(
                    'START WITH %s INCREMENT BY %s MINVALUE %s MAXVALUE %s CACHE %s%s',
                    $settings['start_value'],
                    $settings['increment_by'],
                    $settings['min_value'],
                    $settings['max_value'],
                    $settings['cache_value'],
                    $settings['is_cycled'] === true ? ' CYCLE' : '',
                ),
                'last' => isset($state['last_value']) ? (string) $state['last_value'] : null,
                'called' => ($state['is_called'] ?? false) === true,
                'descending' => str_starts_with((string) ($settings['increment_by'] ?? ''), '-'),
            ];
        }

        return $sequences;
    }

    public function exportScriptFrame(bool $forQuery = false): array
    {
        return [
            'header' => ["SET client_encoding = 'UTF8'", 'SET standard_conforming_strings = on', "SET intervalstyle = 'postgres'"],
            'footer' => ['RESET intervalstyle', 'RESET standard_conforming_strings', 'RESET client_encoding'],
        ];
    }
}
