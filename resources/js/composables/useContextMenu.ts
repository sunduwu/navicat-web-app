import { reactive } from 'vue';
import type { MenuEntry } from '@/types/menu';

export interface ContextMenuState {
    open: boolean;
    x: number;
    y: number;
    items: MenuEntry[];
}

/**
 * Single app-wide context menu. Components call show() from a contextmenu handler;
 * <ContextMenu /> in the layout renders it.
 */
const state = reactive<ContextMenuState>({ open: false, x: 0, y: 0, items: [] });

export function useContextMenu() {
    function show(event: MouseEvent, items: MenuEntry[]): void {
        event.preventDefault();
        event.stopPropagation();
        state.items = items;
        state.x = event.clientX;
        state.y = event.clientY;
        state.open = true;
    }

    function hide(): void {
        state.open = false;
    }

    return { state, show, hide };
}
