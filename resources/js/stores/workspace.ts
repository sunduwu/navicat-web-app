import { defineStore } from 'pinia';
import { computed, ref, shallowRef, watch } from 'vue';
import { isTabKind, type OpenTabOptions, type TabKind, type WorkspaceTab } from '@/types/workspace';

const DEFAULT_TITLES: Record<TabKind, string> = {
    welcome: 'Welcome',
    engines: 'Database Engines',
    shortcuts: 'Keyboard Shortcuts',
    settings: 'Settings',
    structure: 'Structure',
    definition: 'Definition',
    query: 'Query',
    data: 'Data',
    'new-table': 'New Table',
    'new-object': 'New Object',
    exports: 'Exports',
    backups: 'Backups',
    imports: 'Imports',
    users: 'Users',
    roles: 'Roles & Permissions',
    audit: 'Audit Log',
    monitor: 'Server Monitor',
};

/** Says why a tab should not be closed silently (its unsaved work), or null. */
export type CloseGuard = () => string | null;

/** Tabs waiting for the user to confirm they may be closed. */
export interface PendingClose {
    /** Why: the first guard's message. */
    message: string;
    /** Closes them once confirmed. */
    close: () => void;
}

interface PersistedState {
    tabs: WorkspaceTab[];
    activeId: string | null;
}

function storageKey(userId: number | string): string {
    return `dbstudio.workspace.${userId}`;
}

function sanitize(raw: unknown): PersistedState {
    if (typeof raw !== 'object' || raw === null || !Array.isArray((raw as PersistedState).tabs)) {
        return { tabs: [], activeId: null };
    }

    const tabs = (raw as PersistedState).tabs.filter(
        (tab): tab is WorkspaceTab =>
            typeof tab === 'object' &&
            tab !== null &&
            typeof tab.id === 'string' &&
            typeof tab.title === 'string' &&
            isTabKind(tab.kind) &&
            typeof tab.params === 'object' &&
            tab.params !== null,
    );
    const activeId = (raw as PersistedState).activeId;

    return { tabs, activeId: tabs.some((tab) => tab.id === activeId) ? activeId : (tabs[0]?.id ?? null) };
}

/**
 * Open workspace tabs. Persisted per user in localStorage so a reload restores the
 * workspace; tabs never contain secrets or query results.
 */
export const useWorkspaceStore = defineStore('workspace', () => {
    const tabs = ref<WorkspaceTab[]>([]);
    const activeId = ref<string | null>(null);
    const owner = ref<string | null>(null);

    /** Not persisted: registered by mounted tab views that hold unsaved work. */
    const closeGuards = new Map<string, CloseGuard>();
    const pendingClose = shallowRef<PendingClose | null>(null);

    const activeTab = computed(() => tabs.value.find((tab) => tab.id === activeId.value) ?? null);
    const activeIndex = computed(() => tabs.value.findIndex((tab) => tab.id === activeId.value));

    function tabId(kind: TabKind, key: string): string {
        return `${kind}:${key}`;
    }

    function open(kind: TabKind, options: OpenTabOptions = {}): WorkspaceTab {
        const id = tabId(kind, options.key ?? kind);
        const existing = tabs.value.find((tab) => tab.id === id);

        if (existing) {
            activeId.value = existing.id;

            return existing;
        }

        const tab: WorkspaceTab = {
            id,
            kind,
            title: options.title ?? DEFAULT_TITLES[kind],
            params: options.params ?? {},
        };

        // Insert to the right of the active tab, like desktop IDEs.
        const insertAt = activeIndex.value === -1 ? tabs.value.length : activeIndex.value + 1;
        tabs.value.splice(insertAt, 0, tab);
        activeId.value = tab.id;

        return tab;
    }

    function activate(id: string): void {
        if (tabs.value.some((tab) => tab.id === id)) {
            activeId.value = id;
        }
    }

    function setCloseGuard(id: string, guard: CloseGuard | null): void {
        if (guard) {
            closeGuards.set(id, guard);
        } else {
            closeGuards.delete(id);
        }
    }

    /** Close now when no tab among ids holds unsaved work, else ask first (pendingClose). */
    function guarded(ids: string[], closeThem: () => void, force: boolean): void {
        const message = force ? null : (ids.map((id) => closeGuards.get(id)?.() ?? null).find((reason) => reason !== null) ?? null);

        if (message === null) {
            closeThem();
        } else {
            pendingClose.value = { message, close: closeThem };
        }
    }

    function confirmPendingClose(): void {
        const pending = pendingClose.value;
        pendingClose.value = null;
        pending?.close();
    }

    function cancelPendingClose(): void {
        pendingClose.value = null;
    }

    function close(id: string, force = false): void {
        guarded([id], () => closeNow(id), force);
    }

    function closeNow(id: string): void {
        const index = tabs.value.findIndex((tab) => tab.id === id);

        if (index === -1) {
            return;
        }

        tabs.value.splice(index, 1);

        if (activeId.value === id) {
            const neighbour = tabs.value[index] ?? tabs.value[index - 1] ?? null;
            activeId.value = neighbour?.id ?? null;
        }
    }

    function closeOthers(id: string, force = false): void {
        guarded(
            tabs.value.filter((tab) => tab.id !== id).map((tab) => tab.id),
            () => closeOthersNow(id),
            force,
        );
    }

    function closeOthersNow(id: string): void {
        tabs.value = tabs.value.filter((tab) => tab.id === id);
        activeId.value = tabs.value[0]?.id ?? null;
    }

    function closeToRight(id: string, force = false): void {
        const index = tabs.value.findIndex((tab) => tab.id === id);

        guarded(
            index === -1 ? [] : tabs.value.slice(index + 1).map((tab) => tab.id),
            () => closeToRightNow(id),
            force,
        );
    }

    function closeToRightNow(id: string): void {
        const index = tabs.value.findIndex((tab) => tab.id === id);

        if (index === -1) {
            return;
        }

        const removed = tabs.value.splice(index + 1);

        if (removed.some((tab) => tab.id === activeId.value)) {
            activeId.value = id;
        }
    }

    function closeAll(force = false): void {
        guarded(
            tabs.value.map((tab) => tab.id),
            closeAllNow,
            force,
        );
    }

    function closeAllNow(): void {
        tabs.value = [];
        activeId.value = null;
    }

    function move(fromIndex: number, toIndex: number): void {
        if (
            fromIndex === toIndex ||
            fromIndex < 0 ||
            toIndex < 0 ||
            fromIndex >= tabs.value.length ||
            toIndex >= tabs.value.length
        ) {
            return;
        }

        const [tab] = tabs.value.splice(fromIndex, 1);

        if (tab) {
            tabs.value.splice(toIndex, 0, tab);
        }
    }

    function rename(id: string, title: string): void {
        const tab = tabs.value.find((candidate) => candidate.id === id);

        if (tab && title.trim() !== '') {
            tab.title = title;
        }
    }

    /** Merge new values into a tab's params (they are persisted with the workspace). */
    function updateParams(id: string, params: WorkspaceTab['params']): void {
        const tab = tabs.value.find((candidate) => candidate.id === id);

        if (tab) {
            tab.params = { ...tab.params, ...params };
        }
    }

    function cycle(direction: 1 | -1): void {
        if (tabs.value.length === 0) {
            return;
        }

        const next = (activeIndex.value + direction + tabs.value.length) % tabs.value.length;
        activeId.value = tabs.value[next]?.id ?? null;
    }

    /**
     * Load the persisted workspace for a user. Opens the Welcome tab on first use.
     */
    function hydrate(userId: number | string): void {
        owner.value = String(userId);

        let state: PersistedState = { tabs: [], activeId: null };

        try {
            state = sanitize(JSON.parse(localStorage.getItem(storageKey(userId)) ?? 'null'));
        } catch {
            // Corrupt state: start fresh.
        }

        tabs.value = state.tabs;
        activeId.value = state.activeId;

        if (tabs.value.length === 0) {
            open('welcome');
        }
    }

    watch(
        [tabs, activeId],
        () => {
            if (owner.value === null) {
                return;
            }

            try {
                localStorage.setItem(
                    storageKey(owner.value),
                    JSON.stringify({ tabs: tabs.value, activeId: activeId.value } satisfies PersistedState),
                );
            } catch {
                // Quota/storage errors must not break the UI.
            }
        },
        { deep: true, flush: 'sync' },
    );

    return {
        tabs,
        activeId,
        activeTab,
        activeIndex,
        open,
        activate,
        close,
        closeOthers,
        closeToRight,
        closeAll,
        setCloseGuard,
        pendingClose,
        confirmPendingClose,
        cancelPendingClose,
        move,
        cycle,
        rename,
        updateParams,
        hydrate,
        /** The user whose workspace this is (set by hydrate). */
        owner,
    };
});
