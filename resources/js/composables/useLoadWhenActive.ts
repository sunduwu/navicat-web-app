import { computed, watch } from 'vue';
import { useWorkspaceStore } from '@/stores/workspace';
import type { WorkspaceTab } from '@/types/workspace';

/**
 * Runs `load` the first time the tab becomes the active one. Inactive tabs stay mounted
 * (WorkspaceArea uses v-show), so without this every tab restored after a page reload
 * would query the server at once.
 */
export function useLoadWhenActive(tab: () => WorkspaceTab, load: () => Promise<void>) {
    const workspace = useWorkspaceStore();
    const isActive = computed(() => workspace.activeId === tab().id);
    let started = false;

    watch(
        isActive,
        (active) => {
            if (active && !started) {
                started = true;
                void load();
            }
        },
        { immediate: true },
    );

    return { isActive };
}
