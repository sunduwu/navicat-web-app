<script setup lang="ts">
import { X } from 'lucide-vue-next';
import { ref } from 'vue';
import { tabIcon } from '@/components/workspace/tabRegistry';
import { useContextMenu } from '@/composables/useContextMenu';
import { useWorkspaceStore } from '@/stores/workspace';
import type { WorkspaceTab } from '@/types/workspace';

const workspace = useWorkspaceStore();
const contextMenu = useContextMenu();

const dragIndex = ref<number | null>(null);
const dropIndex = ref<number | null>(null);

function onDragStart(event: DragEvent, index: number): void {
    dragIndex.value = index;
    event.dataTransfer?.setData('text/plain', String(index));

    if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move';
    }
}

function onDragOver(event: DragEvent, index: number): void {
    if (dragIndex.value === null) {
        return;
    }

    event.preventDefault();
    dropIndex.value = index;
}

function onDrop(index: number): void {
    if (dragIndex.value !== null) {
        workspace.move(dragIndex.value, index);
    }

    onDragEnd();
}

function onDragEnd(): void {
    dragIndex.value = null;
    dropIndex.value = null;
}

function onAuxClick(event: MouseEvent, tab: WorkspaceTab): void {
    // Middle-click closes, like browsers and IDEs.
    if (event.button === 1) {
        event.preventDefault();
        workspace.close(tab.id);
    }
}

function onContextMenu(event: MouseEvent, tab: WorkspaceTab, index: number): void {
    contextMenu.show(event, [
        { type: 'item', id: 'tab-close', label: 'Close', shortcut: 'Alt+W', action: () => workspace.close(tab.id) },
        {
            type: 'item',
            id: 'tab-close-others',
            label: 'Close Others',
            disabled: workspace.tabs.length < 2,
            action: () => workspace.closeOthers(tab.id),
        },
        {
            type: 'item',
            id: 'tab-close-right',
            label: 'Close Tabs to the Right',
            disabled: index === workspace.tabs.length - 1,
            action: () => workspace.closeToRight(tab.id),
        },
        { type: 'separator' },
        { type: 'item', id: 'tab-close-all', label: 'Close All', action: () => workspace.closeAll() },
    ]);
}
</script>

<template>
    <div
        class="flex h-8 shrink-0 items-end overflow-x-auto border-b border-line bg-surface-2 select-none"
        role="tablist"
        aria-label="Workspace tabs"
    >
        <div
            v-for="(tab, index) in workspace.tabs"
            :id="`tab-${tab.id}`"
            :key="tab.id"
            role="tab"
            :aria-selected="tab.id === workspace.activeId"
            :aria-controls="`tabpanel-${tab.id}`"
            :tabindex="tab.id === workspace.activeId ? 0 : -1"
            draggable="true"
            class="group relative flex h-full max-w-56 min-w-28 shrink-0 cursor-default items-center gap-1.5 border-r border-line pr-1 pl-2.5 text-[12.5px]"
            :class="[
                tab.id === workspace.activeId
                    ? 'bg-surface text-fg after:absolute after:inset-x-0 after:top-0 after:h-0.5 after:bg-accent'
                    : 'text-fg-muted hover:bg-hover hover:text-fg',
                dropIndex === index && dragIndex !== index ? 'outline-2 -outline-offset-2 outline-accent' : '',
            ]"
            @click="workspace.activate(tab.id)"
            @auxclick="onAuxClick($event, tab)"
            @mousedown.middle.prevent
            @contextmenu="onContextMenu($event, tab, index)"
            @keydown.enter="workspace.activate(tab.id)"
            @dragstart="onDragStart($event, index)"
            @dragover="onDragOver($event, index)"
            @drop.prevent="onDrop(index)"
            @dragend="onDragEnd"
        >
            <component :is="tabIcon(tab.kind)" class="size-3.5 shrink-0" :stroke-width="1.75" />
            <span class="flex-1 truncate">{{ tab.title }}</span>
            <button
                type="button"
                tabindex="-1"
                class="grid size-4 shrink-0 place-items-center rounded-sm opacity-0 group-hover:opacity-100 hover:bg-black/10 focus:opacity-100"
                :class="tab.id === workspace.activeId ? 'opacity-70' : ''"
                :aria-label="`Close ${tab.title}`"
                :title="`Close ${tab.title}`"
                @click.stop="workspace.close(tab.id)"
            >
                <X class="size-3" />
            </button>
        </div>
    </div>
</template>
