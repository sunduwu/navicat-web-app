import type { RowFilter, SortClause } from '@/types/data';

export type ExportFormat = 'csv' | 'txt' | 'json' | 'sql' | 'xlsx' | 'xml';

export type ExportStatus = 'queued' | 'running' | 'completed' | 'failed' | 'cancelled' | 'expired';

/** Which rows of a table: all, those of the data tab's filter and search, or the selected ones. */
export type ExportScope = 'all' | 'filter' | 'selected';

/** A row's key as the server finds it again: key column → value. */
export type RowKey = Record<string, string | number | boolean | null>;

/** A background export as the server presents it (ExportPresenter). */
export interface DataExport {
    id: string;
    name: string;
    fileName: string;
    connectionId: number | null;
    connectionName: string;
    format: ExportFormat;
    status: ExportStatus;
    tablesTotal: number;
    tablesDone: number;
    rowsWritten: number;
    /** Engine statistics, not an exact count. */
    rowsEstimate: number | null;
    bytesWritten: number;
    warnings: string[];
    error: { code: string; message: string } | null;
    cancelRequested: boolean;
    /** Running exports: how long the worker has said nothing. */
    silentSeconds: number | null;
    createdAt: string;
    finishedAt: string | null;
    expiresAt: string | null;
}

export interface ExportWorker {
    /** busy: it is writing an export, so it does not look for the next one yet. */
    status: 'online' | 'busy' | 'offline';
    /** PHP extensions of the worker last seen. */
    extensions: string[];
}

export interface ExportList {
    data: DataExport[];
    worker: ExportWorker;
}

/** What the export dialog was opened for. */
export type ExportTarget =
    | {
          kind: 'table';
          connectionId: number;
          database: string;
          schema: string | null;
          table: string;
          /** Views have no structure to export. */
          isView?: boolean;
          /** Read from the server when not given. */
          columns?: string[];
          /** How the data tab shows the table now. */
          view?: { sort: SortClause[]; filter: RowFilter | null; search: string };
          /** Number of rows selected in the data tab, and their keys (null: they cannot be identified). */
          selectedRows?: number;
          selectedKeys?: RowKey[] | null;
          /** The rows to start with; by default the narrowest that is possible. */
          scope?: ExportScope;
      }
    | { kind: 'tables'; connectionId: number; database: string; schema: string | null }
    | { kind: 'query'; connectionId: number; database: string | null; sql: string; name: string };

export type ExportSourcePayload =
    | { kind: 'table'; table: string; columns?: string[]; sort?: SortClause[]; filter?: RowFilter; search?: string }
    | { kind: 'rows'; table: string; columns?: string[]; sort?: SortClause[]; keys: RowKey[] }
    | { kind: 'tables'; tables: string[] }
    | { kind: 'query'; sql: string; name: string };

/** POST /api/connections/{id}/exports */
export interface ExportPayload {
    database: string | null;
    schema?: string | null;
    format: ExportFormat;
    source: ExportSourcePayload;
    options: Record<string, string | boolean>;
}
