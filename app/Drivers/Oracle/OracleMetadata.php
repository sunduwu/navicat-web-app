<?php

declare(strict_types=1);

namespace App\Drivers\Oracle;

use App\Data\Database\Metadata\ColumnInfo;
use App\Data\Database\Metadata\DatabaseInfo;
use App\Data\Database\Metadata\ForeignKeyInfo;
use App\Data\Database\Metadata\IndexInfo;
use App\Data\Database\Metadata\RoutineInfo;
use App\Data\Database\Metadata\SchemaInfo;
use App\Data\Database\Metadata\TableInfo;
use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Metadata\TriggerInfo;
use App\Enums\DatabaseObjectType;
use App\Exceptions\Database\QueryExecutionException;

/**
 * Oracle dictionary queries for the explorer (Phase 8C, spec §3): ALL_* views, every
 * name bound, exact-case identifiers as Oracle stores them.
 */
trait OracleMetadata
{
    /** Definitions longer than this are cut (like the other engines' definition reads). */
    private static int $definitionCap = 1_048_576;

    /**
     * One connection is one service: it is the only "database".
     */
    public function getDatabases(): array
    {
        return [new DatabaseInfo($this->serviceName !== '' ? $this->serviceName : (string) $this->config?->database)];
    }

    public function getSchemas(string $database): array
    {
        $rows = $this->select('SELECT username AS NAME, oracle_maintained AS ORACLE_MAINTAINED FROM all_users ORDER BY username');

        return array_map(
            static fn (array $row): SchemaInfo => new SchemaInfo((string) $row['NAME'], ($row['ORACLE_MAINTAINED'] ?? 'N') === 'Y'),
            $rows,
        );
    }

    public function getTables(string $database, ?string $schema = null): array
    {
        $schema ??= $this->currentSchema;
        $rows = $this->select(
            "SELECT t.table_name AS NAME, 'TABLE' AS KIND, t.num_rows AS ROW_ESTIMATE, c.comments AS COMMENTS
             FROM all_tables t
             LEFT JOIN all_tab_comments c ON c.owner = t.owner AND c.table_name = t.table_name
             WHERE t.owner = ? AND t.dropped = 'NO' AND t.secondary = 'N' AND t.nested = 'NO'
               AND (t.iot_type IS NULL OR t.iot_type = 'IOT')
               AND NOT EXISTS (SELECT 1 FROM all_mviews m WHERE m.owner = t.owner AND m.mview_name = t.table_name)
             UNION ALL
             SELECT v.view_name, 'VIEW', NULL, c.comments
             FROM all_views v
             LEFT JOIN all_tab_comments c ON c.owner = v.owner AND c.table_name = v.view_name
             WHERE v.owner = ?
             UNION ALL
             SELECT m.mview_name, 'MATERIALIZED VIEW', NULL, NULL FROM all_mviews m WHERE m.owner = ?
             ORDER BY 1",
            [$schema, $schema, $schema],
        );

        return array_map(static fn (array $row): TableInfo => new TableInfo(
            name: (string) $row['NAME'],
            schema: $schema,
            kind: match ($row['KIND']) {
                'VIEW' => DatabaseObjectType::View,
                'MATERIALIZED VIEW' => DatabaseObjectType::MaterializedView,
                default => DatabaseObjectType::Table,
            },
            comment: is_string($row['COMMENTS'] ?? null) && $row['COMMENTS'] !== '' ? $row['COMMENTS'] : null,
            rowEstimate: is_numeric($row['ROW_ESTIMATE'] ?? null) ? (int) $row['ROW_ESTIMATE'] : null,
        ), $rows);
    }

    public function getColumns(TableReference $table): array
    {
        $rows = $this->select(
            "SELECT c.column_name AS NAME, c.column_id AS POSITION, c.data_type AS DATA_TYPE, c.data_length AS DATA_LENGTH,
                    c.char_length AS CHAR_LENGTH, c.char_used AS CHAR_USED, c.data_precision AS DATA_PRECISION, c.data_scale AS DATA_SCALE,
                    c.nullable AS NULLABLE, c.data_default AS DATA_DEFAULT, c.identity_column AS IDENTITY_COLUMN,
                    c.hidden_column AS HIDDEN_COLUMN, c.virtual_column AS VIRTUAL_COLUMN, cm.comments AS COMMENTS,
                    (SELECT 'Y' FROM all_constraints k
                       JOIN all_cons_columns kc ON kc.owner = k.owner AND kc.constraint_name = k.constraint_name
                      WHERE k.owner = c.owner AND k.table_name = c.table_name AND k.constraint_type = 'P'
                        AND kc.column_name = c.column_name AND ROWNUM = 1) AS PK
             FROM all_tab_cols c
             LEFT JOIN all_col_comments cm ON cm.owner = c.owner AND cm.table_name = c.table_name AND cm.column_name = c.column_name
             WHERE c.owner = ? AND c.table_name = ? AND c.user_generated = 'YES'
             ORDER BY NVL(c.column_id, 100000 + c.internal_column_id)",
            [$table->schema ?? $this->currentSchema, $table->name],
        );

        $columns = [];

        foreach ($rows as $index => $row) {
            $virtual = ($row['VIRTUAL_COLUMN'] ?? 'NO') === 'YES';
            $default = is_string($row['DATA_DEFAULT'] ?? null) && trim($row['DATA_DEFAULT']) !== '' ? trim($row['DATA_DEFAULT']) : null;
            $type = (string) $row['DATA_TYPE'];

            $columns[] = new ColumnInfo(
                name: (string) $row['NAME'],
                position: $index + 1,
                dataType: self::declaredType($row),
                nullable: ($row['NULLABLE'] ?? 'Y') === 'Y',
                defaultExpression: $virtual || ($row['IDENTITY_COLUMN'] ?? 'NO') === 'YES' ? null : $default,
                autoIncrement: ($row['IDENTITY_COLUMN'] ?? 'NO') === 'YES',
                primaryKey: ($row['PK'] ?? null) === 'Y',
                length: in_array($type, ['VARCHAR2', 'NVARCHAR2', 'CHAR', 'NCHAR'], true) && is_numeric($row['CHAR_LENGTH'] ?? null)
                    ? (int) $row['CHAR_LENGTH']
                    : (is_numeric($row['DATA_LENGTH'] ?? null) && $type === 'RAW' ? (int) $row['DATA_LENGTH'] : null),
                precision: is_numeric($row['DATA_PRECISION'] ?? null) ? (int) $row['DATA_PRECISION'] : null,
                scale: is_numeric($row['DATA_SCALE'] ?? null) ? (int) $row['DATA_SCALE'] : null,
                comment: is_string($row['COMMENTS'] ?? null) && $row['COMMENTS'] !== '' ? $row['COMMENTS'] : null,
                generationExpression: $virtual ? $default : null,
                hidden: ($row['HIDDEN_COLUMN'] ?? 'NO') === 'YES',
            );
        }

        return $columns;
    }

    public function getIndexes(TableReference $table): array
    {
        $rows = $this->select(
            "SELECT i.index_name AS NAME, i.uniqueness AS UNIQUENESS, i.index_type AS INDEX_TYPE, ic.column_name AS COLUMN_NAME,
                    ie.column_expression AS COLUMN_EXPRESSION,
                    (SELECT 'Y' FROM all_constraints k WHERE k.owner = i.table_owner AND k.table_name = i.table_name
                        AND k.index_name = i.index_name AND k.constraint_type = 'P' AND ROWNUM = 1) AS PK
             FROM all_indexes i
             JOIN all_ind_columns ic ON ic.index_owner = i.owner AND ic.index_name = i.index_name
             LEFT JOIN all_ind_expressions ie ON ie.index_owner = ic.index_owner AND ie.index_name = ic.index_name AND ie.column_position = ic.column_position
             WHERE i.table_owner = ? AND i.table_name = ?
             ORDER BY i.index_name, ic.column_position",
            [$table->schema ?? $this->currentSchema, $table->name],
        );

        $indexes = [];

        foreach ($rows as $row) {
            if (($row['INDEX_TYPE'] ?? null) === 'LOB') {
                continue;
            }

            $name = (string) $row['NAME'];
            $expression = is_string($row['COLUMN_EXPRESSION'] ?? null) && $row['COLUMN_EXPRESSION'] !== '' ? trim($row['COLUMN_EXPRESSION']) : null;
            $indexes[$name] ??= ['row' => $row, 'columns' => []];
            $indexes[$name]['columns'][] = $expression ?? (string) $row['COLUMN_NAME'];
        }

        return array_values(array_map(static fn (array $index): IndexInfo => new IndexInfo(
            name: (string) $index['row']['NAME'],
            columns: $index['columns'],
            unique: ($index['row']['UNIQUENESS'] ?? null) === 'UNIQUE',
            primary: ($index['row']['PK'] ?? null) === 'Y',
            method: is_string($index['row']['INDEX_TYPE'] ?? null) ? strtolower($index['row']['INDEX_TYPE']) : null,
        ), $indexes));
    }

    public function getForeignKeys(TableReference $table): array
    {
        $rows = $this->select(
            "SELECT c.constraint_name AS NAME, cc.column_name AS COLUMN_NAME, r.owner AS REF_OWNER, r.table_name AS REF_TABLE,
                    rc.column_name AS REF_COLUMN, c.delete_rule AS DELETE_RULE
             FROM all_constraints c
             JOIN all_cons_columns cc ON cc.owner = c.owner AND cc.constraint_name = c.constraint_name
             JOIN all_constraints r ON r.owner = c.r_owner AND r.constraint_name = c.r_constraint_name
             JOIN all_cons_columns rc ON rc.owner = r.owner AND rc.constraint_name = r.constraint_name AND rc.position = cc.position
             WHERE c.owner = ? AND c.table_name = ? AND c.constraint_type = 'R'
             ORDER BY c.constraint_name, cc.position",
            [$table->schema ?? $this->currentSchema, $table->name],
        );

        $keys = [];

        foreach ($rows as $row) {
            $name = (string) $row['NAME'];
            $keys[$name] ??= ['row' => $row, 'columns' => [], 'referenced' => []];
            $keys[$name]['columns'][] = (string) $row['COLUMN_NAME'];
            $keys[$name]['referenced'][] = (string) $row['REF_COLUMN'];
        }

        return array_values(array_map(static fn (array $key): ForeignKeyInfo => new ForeignKeyInfo(
            name: (string) $key['row']['NAME'],
            columns: $key['columns'],
            referencedTable: new TableReference((string) $key['row']['REF_TABLE'], (string) $key['row']['REF_OWNER']),
            referencedColumns: $key['referenced'],
            // Oracle has no ON UPDATE actions.
            onUpdate: 'NO ACTION',
            onDelete: is_string($key['row']['DELETE_RULE'] ?? null) ? $key['row']['DELETE_RULE'] : null,
        ), $keys));
    }

    public function getRoutines(string $database, ?string $schema = null): array
    {
        $schema ??= $this->currentSchema;
        $rows = $this->select(
            "SELECT object_name AS NAME, object_type AS KIND, status AS STATUS FROM all_objects
             WHERE owner = ? AND object_type IN ('PROCEDURE', 'FUNCTION') ORDER BY object_name",
            [$schema],
        );

        return array_map(static fn (array $row): RoutineInfo => new RoutineInfo(
            name: (string) $row['NAME'],
            schema: $schema,
            kind: $row['KIND'] === 'FUNCTION' ? DatabaseObjectType::Function : DatabaseObjectType::Procedure,
            specificName: (string) $row['NAME'],
            language: 'PL/SQL',
            comment: ($row['STATUS'] ?? 'VALID') === 'INVALID' ? 'Invalid: it does not compile.' : null,
        ), $rows);
    }

    public function getTriggers(string $database, ?string $schema = null): array
    {
        $schema ??= $this->currentSchema;
        $rows = $this->select(
            "SELECT trigger_name AS NAME, table_name AS TABLE_NAME, trigger_type AS TRIGGER_TYPE, triggering_event AS TRIGGERING_EVENT, status AS STATUS
             FROM all_triggers WHERE owner = ? AND base_object_type IN ('TABLE', 'VIEW') ORDER BY trigger_name",
            [$schema],
        );

        return array_map(static function (array $row) use ($schema): TriggerInfo {
            $type = strtoupper((string) ($row['TRIGGER_TYPE'] ?? ''));

            return new TriggerInfo(
                name: (string) $row['NAME'],
                schema: $schema,
                table: (string) $row['TABLE_NAME'],
                timing: match (true) {
                    str_starts_with($type, 'BEFORE') => 'BEFORE',
                    str_starts_with($type, 'AFTER') => 'AFTER',
                    str_starts_with($type, 'INSTEAD OF') => 'INSTEAD OF',
                    $type === 'COMPOUND' => 'COMPOUND',
                    default => null,
                },
                events: array_values(array_filter(array_map('trim', explode(' OR ', strtoupper((string) ($row['TRIGGERING_EVENT'] ?? '')))))),
                enabled: ($row['STATUS'] ?? null) === 'ENABLED',
            );
        }, $rows);
    }

    public function getRoutineDefinition(string $database, ?string $schema, DatabaseObjectType $kind, string $specificName): ?string
    {
        return $this->definition($kind === DatabaseObjectType::Function ? 'FUNCTION' : 'PROCEDURE', $schema ?? $this->currentSchema, $specificName);
    }

    public function getTriggerDefinition(string $database, ?string $schema, string $table, string $name): ?string
    {
        return $this->definition('TRIGGER', $schema ?? $this->currentSchema, $name);
    }

    /**
     * DBMS_METADATA.GET_DDL, or the stored source when the login may not use it for
     * this object (ORA-31603).
     */
    private function definition(string $type, string $schema, string $name): ?string
    {
        try {
            $ddl = OracleValues::lobText($this->select('SELECT DBMS_METADATA.GET_DDL(?, ?, ?) AS DDL FROM dual', [$type, $name, $schema])[0]['DDL'] ?? null, self::$definitionCap);

            if ($ddl !== null && trim($ddl) !== '') {
                return trim($ddl);
            }
        } catch (QueryExecutionException) {
            // Fall back to ALL_SOURCE.
        }

        $lines = $this->select('SELECT text AS TEXT FROM all_source WHERE owner = ? AND name = ? AND type = ? ORDER BY line', [$schema, $name, $type]);

        if ($lines === []) {
            return null;
        }

        $source = implode('', array_map(static fn (array $row): string => (string) ($row['TEXT'] ?? ''), $lines));

        return 'CREATE OR REPLACE '.trim(substr($source, 0, self::$definitionCap));
    }

    /**
     * The type as written in DDL: "VARCHAR2(20 CHAR)", "NUMBER(10,2)", "RAW(16)".
     *
     * @param  array<string, mixed>  $row
     */
    private static function declaredType(array $row): string
    {
        $type = (string) $row['DATA_TYPE'];
        $number = static fn (string $key): ?int => is_numeric($row[$key] ?? null) ? (int) $row[$key] : null;

        return match ($type) {
            'VARCHAR2', 'CHAR' => sprintf('%s(%d%s)', $type, $number('CHAR_LENGTH') ?? $number('DATA_LENGTH') ?? 1, ($row['CHAR_USED'] ?? 'B') === 'C' ? ' CHAR' : ''),
            'NVARCHAR2', 'NCHAR' => sprintf('%s(%d)', $type, $number('CHAR_LENGTH') ?? 1),
            'RAW' => sprintf('RAW(%d)', $number('DATA_LENGTH') ?? 1),
            'FLOAT' => $number('DATA_PRECISION') === null ? 'FLOAT' : sprintf('FLOAT(%d)', $number('DATA_PRECISION')),
            'NUMBER' => match (true) {
                $number('DATA_PRECISION') === null && $number('DATA_SCALE') === null => 'NUMBER',
                $number('DATA_PRECISION') === null => sprintf('NUMBER(*,%d)', $number('DATA_SCALE')),
                ($number('DATA_SCALE') ?? 0) === 0 => sprintf('NUMBER(%d)', $number('DATA_PRECISION')),
                default => sprintf('NUMBER(%d,%d)', $number('DATA_PRECISION'), $number('DATA_SCALE')),
            },
            default => $type,
        };
    }
}
