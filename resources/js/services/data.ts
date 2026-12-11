import { http, request } from '@/services/http';
import type { AppliedChanges, RowChange, RowsQuery, TableLocation, TablePage } from '@/types/data';
import { routes } from '@/utils/routes';

interface Envelope<T> {
    data: T;
}

function rowsPayload(location: TableLocation, query: Partial<RowsQuery>, refresh = false): Record<string, unknown> {
    return {
        ...location,
        page: query.page,
        perPage: query.perPage,
        sort: query.sort,
        filter: query.filter && query.filter.conditions.length > 0 ? query.filter : null,
        search: query.search ? query.search : null,
        refresh: refresh || undefined,
    };
}

/**
 * Client for the table data API: pages of rows, exact counts, and applying edits.
 */
export const dataApi = {
    rows: async (connectionId: number, location: TableLocation, query: RowsQuery, refresh = false): Promise<TablePage> =>
        (await request<Envelope<TablePage>>(() => http.post(routes.api.dataRows(connectionId), rowsPayload(location, query, refresh)))).data,

    /** Exact number of rows matching the filter and search (may be slow on big tables). */
    count: async (connectionId: number, location: TableLocation, query: Pick<RowsQuery, 'filter' | 'search'>): Promise<number> =>
        (await request<Envelope<{ total: number }>>(() => http.post(routes.api.dataCount(connectionId), rowsPayload(location, query), { timeout: 0 }))).data
            .total,

    /** The SQL the changes would run, with values as literals. Runs nothing. */
    preview: async (connectionId: number, location: TableLocation, changes: RowChange[]): Promise<string[]> =>
        (await request<Envelope<{ preview: string[] }>>(() => http.post(routes.api.dataChanges(connectionId), { ...location, changes, dryRun: true })))
            .data.preview,

    /**
     * Apply the changes in one transaction. On failure nothing is applied and the
     * ApiError's details carry the failing change's `index` (and `sqlState`).
     */
    apply: async (connectionId: number, location: TableLocation, changes: RowChange[]): Promise<AppliedChanges> =>
        (await request<Envelope<AppliedChanges>>(() => http.post(routes.api.dataChanges(connectionId), { ...location, changes }, { timeout: 0 }))).data,
};
