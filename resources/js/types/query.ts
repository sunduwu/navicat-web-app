/** A position range in the editor: 1-based lines, UTF-16 columns, end exclusive. */
export interface SqlRange {
    startLine: number;
    startColumn: number;
    endLine: number;
    endColumn: number;
}

export interface BinaryCell {
    type: 'binary';
    size: number;
    previewBase64: string;
    truncated: boolean;
}

export type CellValue = string | number | boolean | null | BinaryCell;

export interface ResultColumnMeta {
    name: string;
    type: string | null;
}

export type StatementStatus = 'succeeded' | 'failed' | 'cancelled';

export interface StatementResult {
    index: number;
    /** The statement's text (the first 2000 characters). */
    sql: string;
    range: SqlRange;
    status: StatementStatus;
    timeMs: number;
    hasResultSet: boolean;
    columns: ResultColumnMeta[];
    rows: CellValue[][];
    rowCount: number;
    /** More rows existed than the row limit. */
    truncated: boolean;
    /** The run's result-set or row budget was spent: rows were not sent. */
    rowsOmitted: boolean;
    affectedRows: number | null;
    messages: string[];
    /** Further result sets of the same statement (a SQL Server batch), in order. */
    moreResults: ResultPart[];
    error: { code: string; message: string; sqlState: string | null; engineCode: string | null } | null;
}

/** One more result set of a statement. */
export interface ResultPart {
    columns: ResultColumnMeta[];
    rows: CellValue[][];
    rowCount: number;
    truncated: boolean;
    rowsOmitted: boolean;
}

export interface QueryRun {
    runId: string;
    database: string | null;
    readOnly: boolean;
    cancelled: boolean;
    transactionRolledBack: boolean;
    statementCount: number;
    notRun: number;
    totalTimeMs: number;
    statements: StatementResult[];
}

/** The script a run was made from, as it was sent. */
export interface RunScript {
    connectionId: number;
    database: string | null;
    sql: string;
}

export interface RunQueryPayload {
    runId: string;
    sql: string;
    database?: string | null;
    maxRows?: number;
    stopOnError?: boolean;
    cursor?: { line: number; column: number };
}

export interface HistoryEntry {
    id: number;
    connectionId: number | null;
    connectionName: string;
    database: string | null;
    preview: string;
    statementCount: number;
    failedCount: number;
    status: 'success' | 'error' | 'cancelled';
    errorMessage: string | null;
    durationMs: number;
    affectedRows: number | null;
    sqlTruncated: boolean;
    createdAt: string;
    sql?: string;
}

export interface HistoryPage {
    data: HistoryEntry[];
    meta: { page: number; lastPage: number; total: number };
}

export interface SavedQuery {
    id: number;
    name: string;
    connectionId: number | null;
    database: string | null;
    updatedAt: string;
    sql?: string;
}

export interface SavedQueryPayload {
    name: string;
    sql: string;
    connectionId: number | null;
    database: string | null;
}
