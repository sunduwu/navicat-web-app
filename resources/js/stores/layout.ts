import { defineStore } from 'pinia';
import { ref, shallowRef, watch } from 'vue';
import type { ExplorerNode, ExplorerObjectType } from '@/types/explorer';

const STORAGE_KEY = 'dbstudio.layout';

interface LayoutState {
    explorerVisible: boolean;
    outputVisible: boolean;
}

function load(): LayoutState {
    try {
        const raw = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? 'null') as Partial<LayoutState> | null;

        return {
            explorerVisible: raw?.explorerVisible ?? true,
            outputVisible: raw?.outputVisible ?? false,
        };
    } catch {
        return { explorerVisible: true, outputVisible: false };
    }
}

/**
 * Visibility of the main panels. Panel sizes are owned by useResizable.
 */
export const useLayoutStore = defineStore('layout', () => {
    const initial = load();
    const explorerVisible = ref(initial.explorerVisible);
    const outputVisible = ref(initial.outputVisible);
    /** Incremented to request focus on the explorer search box. */
    const explorerSearchFocusRequest = ref(0);
    /** Set when a database's objects changed (table designer): the explorer reloads that branch. */
    const explorerReloadRequest = ref<{ connectionId: number; database: string; schema: string | null; group: ExplorerObjectType; nonce: number } | null>(null);

    /** The node selected in the explorer (the Export Wizard exports it). */
    const explorerSelection = shallowRef<ExplorerNode | null>(null);

    watch([explorerVisible, outputVisible], () => {
        localStorage.setItem(
            STORAGE_KEY,
            JSON.stringify({ explorerVisible: explorerVisible.value, outputVisible: outputVisible.value }),
        );
    });

    function toggleExplorer(): void {
        explorerVisible.value = !explorerVisible.value;
    }

    function toggleOutput(): void {
        outputVisible.value = !outputVisible.value;
    }

    function focusExplorerSearch(): void {
        explorerVisible.value = true;
        explorerSearchFocusRequest.value++;
    }

    /** Reload one object list (default: the tables) of a database or schema in the explorer. */
    function requestExplorerReload(connectionId: number, database: string, schema: string | null, group: ExplorerObjectType = 'table'): void {
        explorerReloadRequest.value = { connectionId, database, schema, group, nonce: (explorerReloadRequest.value?.nonce ?? 0) + 1 };
    }

    return {
        explorerVisible,
        outputVisible,
        explorerSearchFocusRequest,
        explorerReloadRequest,
        explorerSelection,
        requestExplorerReload,
        toggleExplorer,
        toggleOutput,
        focusExplorerSearch,
    };
});
