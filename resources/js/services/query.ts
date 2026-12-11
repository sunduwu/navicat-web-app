import { http, request } from '@/services/http';
import type { HistoryEntry, HistoryPage, QueryRun, RunQueryPayload, SavedQuery, SavedQueryPayload } from '@/types/query';
import { routes } from '@/utils/routes';

interface Envelope<T> {
    data: T;
}

/**
 * Client for the SQL editor API: runs, cancellation, history and saved scripts.
 */
export const queryApi = {
    /**
     * Run a script (or the statement at `cursor`). No client timeout: the server
     * enforces statement timeouts, and the user can cancel.
     */
    run: async (connectionId: number, payload: RunQueryPayload): Promise<QueryRun> =>
        (await request<Envelope<QueryRun>>(() => http.post(routes.api.query(connectionId), payload, { timeout: 0 }))).data,

    /** Ask the server to interrupt a run. Resolves to whether a running statement was interrupted. */
    cancel: async (connectionId: number, runId: string): Promise<boolean> =>
        (await request<Envelope<{ interrupted: boolean }>>(() => http.post(routes.api.cancelQuery(connectionId, runId)))).data.interrupted,

    history: (options: { connectionId?: number | null; search?: string; page?: number } = {}) =>
        request<HistoryPage>(() =>
            http.get(routes.api.queryHistory(), {
                params: {
                    connection: options.connectionId ?? undefined,
                    search: options.search ? options.search : undefined,
                    page: options.page ?? undefined,
                },
            }),
        ),

    historyEntry: async (id: number): Promise<HistoryEntry> =>
        (await request<Envelope<HistoryEntry>>(() => http.get(routes.api.queryHistoryEntry(id)))).data,

    deleteHistoryEntry: async (id: number): Promise<void> => {
        await request(() => http.delete(routes.api.queryHistoryEntry(id)));
    },

    clearHistory: async (connectionId?: number | null): Promise<void> => {
        await request(() => http.delete(routes.api.queryHistory(), { params: { connection: connectionId ?? undefined } }));
    },

    savedQueries: async (): Promise<SavedQuery[]> =>
        (await request<Envelope<SavedQuery[]>>(() => http.get(routes.api.savedQueries()))).data,

    savedQuery: async (id: number): Promise<SavedQuery> =>
        (await request<Envelope<SavedQuery>>(() => http.get(routes.api.savedQuery(id)))).data,

    createSavedQuery: async (payload: SavedQueryPayload): Promise<SavedQuery> =>
        (await request<Envelope<SavedQuery>>(() => http.post(routes.api.savedQueries(), payload))).data,

    updateSavedQuery: async (id: number, payload: SavedQueryPayload): Promise<SavedQuery> =>
        (await request<Envelope<SavedQuery>>(() => http.put(routes.api.savedQuery(id), payload))).data,

    deleteSavedQuery: async (id: number): Promise<void> => {
        await request(() => http.delete(routes.api.savedQuery(id)));
    },
};
