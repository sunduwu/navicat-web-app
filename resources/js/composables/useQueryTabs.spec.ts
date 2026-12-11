import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it } from 'vitest';
import { queryParams, useQueryTabs } from '@/composables/useQueryTabs';
import { useWorkspaceStore } from '@/stores/workspace';
import { loadDraft } from '@/utils/queryDrafts';

describe('useQueryTabs', () => {
    beforeEach(() => {
        localStorage.clear();
        setActivePinia(createPinia());
        useWorkspaceStore().hydrate(7);
    });

    it('opens a new numbered tab each time, after the highest open number', () => {
        const { openQuery } = useQueryTabs();
        const workspace = useWorkspaceStore();

        const first = openQuery({ connectionId: 1, database: 'shop' });
        const second = openQuery();
        workspace.close(first.id);
        const third = openQuery();

        expect(first.title).toBe('Query 1');
        expect(second.title).toBe('Query 2');
        expect(third.title).toBe('Query 3');
        expect(queryParams(first.params)).toEqual({ connectionId: 1, database: 'shop', savedQueryId: null });
    });

    it('focuses a saved query that is already open and stores the initial SQL as its draft', () => {
        const { openQuery } = useQueryTabs();
        const workspace = useWorkspaceStore();

        const tab = openQuery({ savedQueryId: 5, title: 'Report', sql: 'SELECT 1' });
        openQuery();
        const again = openQuery({ savedQueryId: 5, title: 'Report', sql: 'SELECT 2' });

        expect(again.id).toBe(tab.id);
        expect(workspace.activeId).toBe(tab.id);
        expect(loadDraft('7', tab.id)).toBe('SELECT 1');
    });

    it('finds a saved script in a tab where it was first saved', () => {
        const { openQuery } = useQueryTabs();
        const workspace = useWorkspaceStore();

        const tab = openQuery();
        workspace.updateParams(tab.id, { savedQueryId: 9 });
        openQuery();

        expect(openQuery({ savedQueryId: 9, title: 'Report', sql: 'SELECT 9' }).id).toBe(tab.id);
        expect(workspace.tabs.filter((candidate) => candidate.kind === 'query')).toHaveLength(2);
    });

    it('reads persisted params defensively', () => {
        expect(queryParams({ connectionId: '1', database: '', savedQueryId: 2 })).toEqual({
            connectionId: null,
            database: null,
            savedQueryId: 2,
        });
    });
});
