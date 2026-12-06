<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Cable, ListCollapse, Plus, RefreshCw, Search, X } from 'lucide-vue-next';
import { computed, nextTick, ref, toRef, watch } from 'vue';
import EngineStatusList from '@/components/explorer/EngineStatusList.vue';
import ExplorerTree from '@/components/explorer/ExplorerTree.vue';
import { useAppCommands } from '@/composables/useAppCommands';
import { useContextMenu } from '@/composables/useContextMenu';
import { useExplorerTree } from '@/composables/useExplorerTree';
import { useLayoutStore } from '@/stores/layout';
import { useMessagesStore } from '@/stores/messages';
import type { ConnectionSummary, DatabaseEngine } from '@/types';
import type { ExplorerNode } from '@/types/explorer';
import type { MenuEntry } from '@/types/menu';

const props = defineProps<{
    connections: ConnectionSummary[];
    engines: DatabaseEngine[];
}>();

const layout = useLayoutStore();
const messages = useMessagesStore();
const contextMenu = useContextMenu();
const { commands, item } = useAppCommands();

const searchInput = ref<HTMLInputElement | null>(null);
const selectedId = ref<string | null>(null);
const refreshing = ref(false);

const roots = computed<ExplorerNode[]>(() =>
    props.connections.map((connection) => ({
        id: `conn:${connection.id}`,
        label: connection.name,
        kind: 'connection',
        expandable: true,
        engine: connection.type,
        color: connection.color,
    })),
);

/**
 * Metadata loading is wired to the API in Phase 3. Until then expanding a node
 * reports that honestly instead of showing invented objects.
 */
async function loadChildren(): Promise<ExplorerNode[]> {
    throw new Error('Browsing database objects is available in Phase 3.');
}

const tree = useExplorerTree(toRef(() => roots.value), loadChildren);

watch(
    () => layout.explorerSearchFocusRequest,
    async () => {
        await nextTick();
        searchInput.value?.focus();
        searchInput.value?.select();
    },
);

function refresh(): void {
    refreshing.value = true;
    router.reload({
        only: ['connections', 'engines'],
        onSuccess: () => messages.push('info', 'Explorer refreshed.'),
        onError: () => messages.push('error', 'Could not refresh the explorer.'),
        onFinish: () => (refreshing.value = false),
    });
}

function onTreeContextMenu(event: MouseEvent, node: ExplorerNode): void {
    const entries: MenuEntry[] = [
        {
            type: 'item',
            id: 'node-refresh',
            label: 'Refresh',
            icon: RefreshCw,
            action: () => void tree.refresh(node),
        },
    ];

    contextMenu.show(event, entries);
}

function onBackgroundContextMenu(event: MouseEvent): void {
    contextMenu.show(event, [
        item(commands.newConnection),
        { type: 'separator' },
        { type: 'item', id: 'explorer-refresh', label: 'Refresh', icon: RefreshCw, action: refresh },
        { type: 'item', id: 'explorer-collapse', label: 'Collapse All', icon: ListCollapse, action: tree.collapseAll },
    ]);
}

function onOpen(node: ExplorerNode): void {
    if (node.expandable) {
        void tree.toggle(node);
    }
}
</script>

<template>
    <aside class="flex h-full min-h-0 flex-col bg-surface" aria-label="Database explorer">
        <div class="flex h-7 shrink-0 items-center gap-0.5 border-b border-line bg-surface-2 pr-1 pl-2">
            <span class="text-[11px] font-semibold tracking-wide text-fg-muted uppercase">Connections</span>
            <div class="ml-auto flex items-center">
                <button
                    type="button"
                    disabled
                    class="grid size-6 place-items-center rounded text-fg-muted disabled:cursor-not-allowed disabled:opacity-40"
                    :title="`New Connection — ${commands.newConnection.unavailable}`"
                    aria-label="New connection (not yet available)"
                >
                    <Plus class="size-3.5" />
                </button>
                <button
                    type="button"
                    class="grid size-6 place-items-center rounded text-fg-muted hover:bg-hover hover:text-fg"
                    title="Refresh"
                    aria-label="Refresh explorer"
                    :disabled="refreshing"
                    @click="refresh"
                >
                    <RefreshCw class="size-3.5" :class="refreshing ? 'animate-spin' : ''" />
                </button>
                <button
                    type="button"
                    class="grid size-6 place-items-center rounded text-fg-muted hover:bg-hover hover:text-fg"
                    title="Collapse all"
                    aria-label="Collapse all"
                    @click="tree.collapseAll()"
                >
                    <ListCollapse class="size-3.5" />
                </button>
            </div>
        </div>

        <div class="shrink-0 border-b border-line p-1.5">
            <label class="relative block">
                <span class="sr-only">Search loaded objects</span>
                <Search class="pointer-events-none absolute top-1/2 left-2 size-3.5 -translate-y-1/2 text-fg-subtle" />
                <input
                    ref="searchInput"
                    v-model="tree.query.value"
                    type="search"
                    placeholder="Search objects  ( / )"
                    class="h-6 w-full rounded border border-line bg-surface-2 pr-6 pl-7 text-[12px] placeholder:text-fg-subtle focus:border-accent focus:outline-none"
                    @keydown.escape="tree.query.value = ''"
                />
                <button
                    v-if="tree.query.value"
                    type="button"
                    class="absolute top-1/2 right-1 grid size-4 -translate-y-1/2 place-items-center rounded text-fg-subtle hover:text-fg"
                    aria-label="Clear search"
                    @click="tree.query.value = ''"
                >
                    <X class="size-3" />
                </button>
            </label>
        </div>

        <div class="min-h-0 flex-1 overflow-auto" @contextmenu="onBackgroundContextMenu">
            <ExplorerTree
                v-if="tree.rows.value.length > 0"
                :rows="tree.rows.value"
                :selected-id="selectedId"
                @select="selectedId = $event.id"
                @toggle="tree.toggle($event)"
                @expand="tree.expand($event)"
                @collapse="tree.collapse($event)"
                @open="onOpen"
                @contextmenu="onTreeContextMenu"
            />

            <p v-else-if="tree.query.value && connections.length > 0" class="px-3 py-4 text-center text-[12px] text-fg-subtle">
                No loaded objects match “{{ tree.query.value }}”.
            </p>

            <div v-else class="flex flex-col items-center gap-2 px-4 py-8 text-center" data-testid="explorer-empty">
                <Cable class="size-8 text-fg-subtle" :stroke-width="1.25" />
                <p class="text-[12.5px] font-medium">No connections yet</p>
                <p class="text-[12px] leading-relaxed text-fg-muted">
                    Saved database connections will appear here. Connection management is
                    <span class="font-medium">available in Phase 2</span>.
                </p>
            </div>
        </div>

        <EngineStatusList :engines="engines" />
    </aside>
</template>
