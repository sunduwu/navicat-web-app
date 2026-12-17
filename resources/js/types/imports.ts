import type { ExportWorker } from '@/types/exports';
import type { TableDefinition } from '@/types/schema';

export type ImportFormat = 'csv' | 'txt' | 'json' | 'xml' | 'xlsx' | 'sql';

export type ImportStatus = 'uploading' | 'inspecting' | 'ready' | 'queued' | 'running' | 'completed' | 'failed' | 'cancelled';

/** What the worker guessed from the first rows of the file. */
export type DetectedType = 'integer' | 'decimal' | 'boolean' | 'date' | 'datetime' | 'text' | 'binary';

export type DuplicateAction = 'report' | 'keep' | 'update';

export type DateOrder = 'iso' | 'dmy' | 'mdy';

export interface ImportField {
    name: string;
    type: DetectedType;
    maxLength: number | null;
    nullable: boolean;
    /** The engine's type for a new table's column (null when the rows go into a table). */
    suggestedType: string | null;
}

export interface ImportTableColumn {
    name: string;
    dataType: string;
    kind: string;
    nullable: boolean;
    hasDefault: boolean;
    /** Computed by the database: never imported into. */
    generated: boolean;
}

export interface ImportBadRow {
    /** Line, row or record of the file (see positionName). */
    position: number;
    column: string | null;
    reason: string;
}

/** What the worker read from the file, and the table it goes into. */
export interface ImportInspection {
    fields: ImportField[];
    /** Up to 50 rows, values in the order of `fields`; null is NULL. */
    rows: (string | null)[][];
    /** XLSX: the sheets of the workbook. */
    sheets: string[];
    table: { columns: ImportTableColumn[]; keys: string[][]; transactional: boolean; version: string } | null;
    badRows: ImportBadRow[];
    /** SQL: the first statements, with the line each starts on. */
    statements?: { line: number; text: string }[];
    error: { code: string; message: string } | null;
}

/** An import as the server presents it (ImportPresenter). */
export interface DataImport {
    id: string;
    name: string;
    connectionId: number | null;
    connectionName: string;
    format: ImportFormat;
    positionName: 'line' | 'row' | 'record';
    status: ImportStatus;
    target: { database: string; schema: string | null; table: string | null };
    fileBytes: number;
    receivedBytes: number;
    bytesRead: number;
    rows: { read: number; inserted: number; updated: number; kept: number; bad: number };
    statementsRun: number;
    warnings: string[];
    error: { code: string; message: string } | null;
    hasRejectedRows: boolean;
    cancelRequested: boolean;
    silentSeconds: number | null;
    createdAt: string;
    finishedAt: string | null;
    expiresAt: string | null;
}

/** GET /api/imports/{id}: with what was read from the file. */
export interface DataImportDetail extends DataImport {
    inspection: ImportInspection | null;
    badRows: ImportBadRow[];
}

export interface ImportList {
    data: DataImport[];
    worker: ExportWorker;
}

/** What the import wizard was opened for. */
export interface ImportTarget {
    kind: 'table' | 'new-table' | 'sql';
    connectionId: number;
    database: string;
    schema: string | null;
    /** The table the rows go into (kind 'table'). */
    table?: string;
}

/** How the worker reads the file. Options a format does not use are ignored. */
export interface ReaderOptions {
    delimiter: string;
    header: boolean;
    encoding: string;
    nullText: string;
    undoFormulaProtection: boolean;
    sheet: string | null;
}

/** POST /api/connections/{id}/imports */
export interface CreateImportPayload {
    name: string;
    size: number;
    format: ImportFormat;
    target: { database: string; schema: string | null; table: string | null };
}

/** POST /api/imports/{id}/start; an SQL file sends {}. */
export interface StartImportPayload {
    mappings: { field: string; column: string }[];
    newTable: { definition: TableDefinition; planHash: string } | null;
    duplicates: DuplicateAction;
    key: string[] | null;
    badRows: 'stop' | 'skip';
    maxBadRows: number;
    dateOrder: DateOrder;
    acceptNoRollback: boolean;
}
