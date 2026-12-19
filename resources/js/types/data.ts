import type { CellValue } from '@/types/query';

/** Where a table lives (database, and schema on engines that have them). */
export interface TableLocation {
    database: string;
    schema: string | null;
    table: string;
}

export interface DataColumn {
    name: string;
    dataType: string;
    nullable: boolean;
    default: string | null;
    autoIncrement: boolean;
    primaryKey: boolean;
    /** Computed by the server: never written. */
    generated: boolean;
    /** Holds bytes: shown as binary, not edited as text. */
    binary: boolean;
    /** Why the engine does not let the grid write it (e.g. "identity"), or null. */
    readOnly: string | null;
    /** Hidden by the engine (CockroachDB's rowid): kept for row keys, hidden in the grid. */
    hidden?: boolean;
}

export type SortDirection = 'asc' | 'desc';

export interface SortClause {
    column: string;
    direction: SortDirection;
}

export const FILTER_OPERATORS = [
    'eq',
    'ne',
    'lt',
    'lte',
    'gt',
    'gte',
    'contains',
    'not_contains',
    'starts_with',
    'ends_with',
    'is_null',
    'is_not_null',
    'is_empty',
    'is_not_empty',
] as const;

export type FilterOperator = (typeof FILTER_OPERATORS)[number];

export interface FilterCondition {
    column: string;
    operator: FilterOperator;
    value?: string;
}

export interface RowFilter {
    matchAll: boolean;
    conditions: FilterCondition[];
}

export interface TableEditing {
    insert: boolean;
    update: boolean;
    delete: boolean;
    /** Why something is not allowed. */
    reason: string | null;
}

export interface TablePage {
    table: { database: string; schema: string | null; name: string; kind: string };
    columns: DataColumn[];
    rows: CellValue[][];
    page: number;
    perPage: number;
    hasMore: boolean;
    rowEstimate: number | null;
    orderBy: SortClause[];
    /** Columns that identify one row; null when the table has none. */
    key: string[] | null;
    editing: TableEditing;
    timeMs: number;
}

export interface RowsQuery {
    page: number;
    perPage: number;
    sort: SortClause[];
    filter: RowFilter | null;
    search: string;
}

/** A value sent for a column: text typed in the grid, an original value, or NULL. */
export type EditValue = string | number | boolean | null;

export type RowChange =
    | { type: 'insert'; values: Record<string, EditValue> }
    | { type: 'update'; key: Record<string, EditValue>; values: Record<string, EditValue> }
    | { type: 'delete'; key: Record<string, EditValue> };

export interface AppliedChanges {
    inserted: number;
    updated: number;
    deleted: number;
    timeMs: number;
}
