/**
 * The table designer's model. Field names mirror the server's TableDefinition::toArray().
 */

export type DefaultKind = 'none' | 'null' | 'literal' | 'expression' | 'preserved';

export interface DefaultValue {
    kind: DefaultKind;
    /** The literal text, the expression, or the preserved SQL (null for none/null). */
    value: string | null;
}

export interface ColumnDefinition {
    name: string;
    /** The live column this edits; null for a column added in the designer. */
    originalName: string | null;
    type: string;
    nullable: boolean;
    default: DefaultValue;
    autoIncrement: boolean;
    comment: string | null;
    charset: string | null;
    collation: string | null;
    onUpdate: string | null;
    generationExpression: string | null;
    /** Set for columns the designer keeps as they are (e.g. generated columns): drop-only. */
    lockReason: string | null;
}

export type IndexKind = 'index' | 'unique';

export interface IndexDefinition {
    name: string;
    originalName: string | null;
    columns: string[];
    kind: IndexKind;
    method: string | null;
    /** A UNIQUE constraint (PostgreSQL, SQLite) rather than a plain index. */
    constraint: boolean;
    /** Expression, prefix or partial indexes: drop-only. */
    lockReason: string | null;
    definition: string | null;
}

export interface ForeignKeyDefinition {
    name: string;
    originalName: string | null;
    columns: string[];
    referencedSchema: string | null;
    referencedTable: string;
    referencedColumns: string[];
    onUpdate: string | null;
    onDelete: string | null;
}

export interface TableOptions {
    comment: string | null;
    engine: string | null;
    charset: string | null;
    collation: string | null;
}

export interface TableDefinition {
    name: string;
    columns: ColumnDefinition[];
    primaryKey: string[];
    primaryKeyName: string | null;
    indexes: IndexDefinition[];
    foreignKeys: ForeignKeyDefinition[];
    options: TableOptions;
    checkConstraints: string[];
    originalSql: string | null;
}

export type TableOption = 'comment' | 'engine' | 'charset' | 'collation';

export interface SchemaEditorInfo {
    types: string[];
    defaultExpressions: string[];
    referentialActions: string[];
    indexMethods: string[];
    supportsColumnOrder: boolean;
    supportsAutoIncrement: boolean;
    tableOptions: TableOption[];
}

export interface ReferencingForeignKey {
    name: string;
    schema: string | null;
    table: string;
    columns: string[];
}

export interface TableDefinitionRead {
    definition: TableDefinition;
    version: string;
    info: SchemaEditorInfo;
    referencedBy: ReferencingForeignKey[];
}

export interface SchemaWarning {
    code: string;
    message: string;
    destructive: boolean;
}

export interface SchemaPlan {
    statements: string[];
    warnings: SchemaWarning[];
    /** Applied all-or-nothing (false on MySQL/MariaDB when there are several statements). */
    atomic: boolean;
    /** SQLite: the table is rebuilt (copied into a new table). */
    rebuild: boolean;
    destructive: boolean;
    empty: boolean;
    planHash: string;
}

export interface SchemaApplied {
    applied: string[];
    timeMs: number;
    definition?: TableDefinition;
    version?: string;
}

/** Where the definition is saved: `table` is the table being edited, null to create one. */
export interface SchemaTarget {
    database: string;
    schema: string | null;
    table: string | null;
}

export interface SchemaChangeRequest extends SchemaTarget {
    definition: TableDefinition;
    baseVersion: string | null;
}

export type TableActionKind = 'rename' | 'truncate' | 'drop';

export interface TableActionRequest {
    database: string;
    schema: string | null;
    table: string;
    action: TableActionKind;
    newName?: string;
    cascade?: boolean;
    confirmName?: string;
}

/** The failure details of an apply (ApiError.details.details). */
export interface SchemaFailureDetails {
    applied: string[];
    failedIndex: number | null;
}
