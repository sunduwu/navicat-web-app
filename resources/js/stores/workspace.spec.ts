import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it } from 'vitest';
import { useWorkspaceStore } from '@/stores/workspace';

describe('workspace store', () => {
    beforeEach(() => {
        localStorage.clear();
        setActivePinia(createPinia());
    });

    it('opens the welcome tab on first hydrate', () => {
        const store = useWorkspaceStore();
        store.hydrate(1);

        expect(store.tabs.map((tab) => tab.kind)).toEqual(['welcome']);
        expect(store.activeTab?.kind).toBe('welcome');
    });

    it('focuses an existing singleton tab instead of duplicating it', () => {
        const store = useWorkspaceStore();
        store.hydrate(1);
        store.open('engines');
        store.open('welcome');
        store.open('engines');

        expect(store.tabs).toHaveLength(2);
        expect(store.activeTab?.kind).toBe('engines');
    });

    it('inserts new tabs to the right of the active tab', () => {
        const store = useWorkspaceStore();
        store.hydrate(1);
        store.open('engines');
        store.activate('welcome:welcome');
        store.open('settings');

        expect(store.tabs.map((tab) => tab.kind)).toEqual(['welcome', 'settings', 'engines']);
    });

    it('activates a neighbour when closing the active tab', () => {
        const store = useWorkspaceStore();
        store.hydrate(1);
        store.open('engines');
        store.open('settings');
        store.activate('engines:engines');
        store.close('engines:engines');

        expect(store.activeTab?.kind).toBe('settings');

        store.close('settings:settings');
        expect(store.activeTab?.kind).toBe('welcome');

        store.close('welcome:welcome');
        expect(store.activeTab).toBeNull();
    });

    it('supports close others, close to right, close all and reordering', () => {
        const store = useWorkspaceStore();
        store.hydrate(1);
        store.open('engines');
        store.open('shortcuts');
        store.open('settings');

        store.move(0, 3);
        expect(store.tabs.map((tab) => tab.kind)).toEqual(['engines', 'shortcuts', 'settings', 'welcome']);

        store.closeToRight('shortcuts:shortcuts');
        expect(store.tabs.map((tab) => tab.kind)).toEqual(['engines', 'shortcuts']);
        expect(store.activeTab?.kind).toBe('shortcuts');

        store.closeOthers('engines:engines');
        expect(store.tabs.map((tab) => tab.kind)).toEqual(['engines']);

        store.closeAll();
        expect(store.tabs).toEqual([]);
    });

    it('cycles through tabs in both directions', () => {
        const store = useWorkspaceStore();
        store.hydrate(1);
        store.open('engines');

        store.cycle(1);
        expect(store.activeTab?.kind).toBe('welcome');
        store.cycle(-1);
        expect(store.activeTab?.kind).toBe('engines');
    });

    it('persists per user and restores, dropping unknown tab kinds', () => {
        const first = useWorkspaceStore();
        first.hydrate(7);
        first.open('settings');

        setActivePinia(createPinia());
        const restored = useWorkspaceStore();
        restored.hydrate(7);
        expect(restored.tabs.map((tab) => tab.kind)).toEqual(['welcome', 'settings']);
        expect(restored.activeTab?.kind).toBe('settings');

        localStorage.setItem(
            'dbstudio.workspace.8',
            JSON.stringify({ tabs: [{ id: 'x', kind: 'evil', title: 'x', params: {} }], activeId: 'x' }),
        );
        setActivePinia(createPinia());
        const otherUser = useWorkspaceStore();
        otherUser.hydrate(8);
        expect(otherUser.tabs.map((tab) => tab.kind)).toEqual(['welcome']);
    });

    it('recovers from corrupt persisted state', () => {
        localStorage.setItem('dbstudio.workspace.9', '{not json');
        const store = useWorkspaceStore();
        store.hydrate(9);

        expect(store.tabs.map((tab) => tab.kind)).toEqual(['welcome']);
    });

    it('asks before closing tabs that hold unsaved work', () => {
        const store = useWorkspaceStore();
        store.hydrate(1);
        store.open('engines');
        store.setCloseGuard('engines:engines', () => 'Unsaved edits.');

        store.closeAll();
        expect(store.tabs).toHaveLength(2);
        expect(store.pendingClose?.message).toBe('Unsaved edits.');

        store.cancelPendingClose();
        expect(store.pendingClose).toBeNull();

        store.closeOthers('engines:engines');
        expect(store.tabs.map((tab) => tab.kind)).toEqual(['engines']);

        store.close('engines:engines');
        store.confirmPendingClose();
        expect(store.tabs).toHaveLength(0);
    });

    it('closes guarded tabs without asking when forced or when the guard has nothing to say', () => {
        const store = useWorkspaceStore();
        store.hydrate(1);
        store.setCloseGuard('welcome:welcome', () => null);
        store.close('welcome:welcome');
        expect(store.tabs).toHaveLength(0);

        store.open('settings');
        store.setCloseGuard('settings:settings', () => 'Unsaved.');
        store.close('settings:settings', true);
        expect(store.tabs).toHaveLength(0);
        expect(store.pendingClose).toBeNull();
    });
});
