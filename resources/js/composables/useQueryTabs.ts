import { useWorkspaceStore } from '@/stores/workspace';
import { saveDraft } from '@/utils/queryDrafts';

type TabParams = Record<string, string | number | boolean | null>;

export interface QueryTabParams {
    connectionId: number | null;
    database: string | null;
    /** Set once the script is saved (or when opened from a saved query). */
    savedQueryId: number | null;
}

/** Reads a query tab's params back from the (persisted, untyped) tab params. */
export function queryParams(params: TabParams): QueryTabParams {
    const { connectionId, database, savedQueryId } = params;

    return {
        connectionId: typeof connectionId === 'number' ? connectionId : null,
        database: typeof database === 'string' && database !== '' ? database : null,
        savedQueryId: typeof savedQueryId === 'number' ? savedQueryId : null,
    };
}

function newKey(): string {
    return typeof crypto.randomUUID === 'function'
        ? crypto.randomUUID()
        : [...crypto.getRandomValues(new Uint8Array(16))].map((byte) => byte.toString(16).padStart(2, '0')).join('');
}

/**
 * Opens SQL editor tabs. Every call opens a new tab, except for a saved query that is
 * already open, which is focused instead.
 */
export function useQueryTabs() {
    const workspace = useWorkspaceStore();

    function openQuery(options: Partial<QueryTabParams> & { sql?: string; title?: string } = {}) {
        const savedQueryId = options.savedQueryId ?? null;
        const key = savedQueryId !== null ? `saved:${savedQueryId}` : newKey();
        // A saved script is open once, whether it was opened from the list or saved from a new tab.
        const existing = workspace.tabs.find(
            (tab) => tab.kind === 'query' && (tab.id === `query:${key}` || (savedQueryId !== null && queryParams(tab.params).savedQueryId === savedQueryId)),
        );

        if (existing) {
            workspace.activate(existing.id);

            return existing;
        }

        const id = `query:${key}`;
        // "Query N": one more than the highest N among the open tabs.
        const untitled = Math.max(
            0,
            ...workspace.tabs.map((tab) => /^Query (\d+)$/.exec(tab.title)).map((match) => (match ? Number(match[1]) : 0)),
        );

        // The text is stored before the tab mounts, so the editor opens with it.
        if (options.sql !== undefined) {
            saveDraft(workspace.owner, id, options.sql);
        }

        return workspace.open('query', {
            key,
            title: options.title ?? `Query ${untitled + 1}`,
            params: {
                connectionId: options.connectionId ?? null,
                database: options.database ?? null,
                savedQueryId,
            },
        });
    }

    return { openQuery };
}
