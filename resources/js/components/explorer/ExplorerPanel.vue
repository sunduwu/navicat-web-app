<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import {
    Cable,
    CopyPlus,
    ListCollapse,
    Pencil,
    Plug,
    PlugZap,
    Plus,
    RefreshCw,
    RotateCw,
    Search,
    Trash2,
    Unplug,
    X,
} from 'lucide-vue-next';
import { computed, nextTick, ref, toRef, watch } from 'vue';
import ConfirmDeleteConnectionDialog from '@/components/dialogs/ConfirmDeleteConnectionDialog.vue';
import ConnectionDialog from '@/components/dialogs/ConnectionDialog.vue';
import EngineStatusList from '@/components/explorer/EngineStatusList.vue';
import ExplorerTree from '@/components/explorer/ExplorerTree.vue';
import { useAppCommands } from '@/composables/useAppCommands';
import { useContextMenu } from '@/composables/useContextMenu';
import { useExplorerTree } from '@/composables/useExplorerTree';
import { useConnectionsStore } from '@/stores/connections';
import { useLayoutStore } from '@/stores/layout';
import { useMessagesStore } from '@/stores/messages';
import type { ConnectionProfile, DatabaseEngine } from '@/types';
import type { ExplorerNode } from '@/types/explorer';
import type { MenuEntry } from '@/types/menu';

const props = defineProps<{
    connections: ConnectionProfile[];
    engines: DatabaseEngine[];
}>();

const page = usePage();
const layout = useLayoutStore();
const messages = useMessagesStore();
const store = useConnectionsStore();
const contextMenu = useContextMenu();
const { commands, item } = useAppCommands();

const canManage = computed(() => page.props.auth.permissions.includes('connections.manage'));

const searchInput = ref<HTMLInputElement | null>(null);
const selectedId = ref<string | null>(null);
const refreshing = ref(false);

watch(
    () => props.connections,
    (connections) => store.hydrate(connections),
    { immediate: true },
);

const nodeId = (profile: ConnectionProfile): string => `conn:${profile.id}`;
const profileOf = (node: ExplorerNode): ConnectionProfile | undefined =>
    node.kind === 'connection' ? store.byId(Number(node.id.slice('conn:'.length))) : undefined;

function describe(profile: ConnectionProfile): string {
    const target = profile.filePath ?? `${profile.host}:${profile.effectivePort ?? ''}${profile.database ? `/${profile.database}` : ''}`;
    const status = profile.state.status === 'connected'
        ? `Connected${profile.state.serverVersion ? ` — ${profile.state.serverVersion}` : ''}`
        : profile.lastError
          ? `Last error: ${profile.lastError.message ?? profile.lastError.code}`
          : 'Not connected';

    return `${profile.engineLabel} · ${target}\n${status}`;
}

const roots = computed<ExplorerNode[]>(() =>
    store.sorted.map((profile) => ({
        id: nodeId(profile),
        label: profile.name,
        kind: 'connection',
        expandable: true,
        engine: profile.type,
        color: profile.color,
        detail: profile.folder ?? undefined,
        title: describe(profile),
        status: store.busy[profile.id]
            ? 'busy'
            : profile.state.status === 'connected'
              ? 'connected'
              : profile.lastError
                ? 'error'
                : 'disconnected',
    })),
);

/**
 * Expanding a connection connects to it (real server round-trip). Browsing databases
 * and objects is wired to the API in Phase 3; until then the node reports that.
 */
async function loadChildren(node: ExplorerNode): Promise<ExplorerNode[]> {
    const profile = profileOf(node);

    if (profile && profile.state.status !== 'connected') {
        const connected = await store.connect(profile.id);

        if (!connected) {
            throw new Error(store.byId(profile.id)?.lastError?.message ?? 'Could not connect.');
        }
    }

    messages.push('info', 'Browsing databases and objects is available in Phase 3.');

    return [];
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

async function refresh(): Promise<void> {
    refreshing.value = true;

    try {
        await store.refresh();
        messages.push('info', 'Connections refreshed.');
    } catch {
        messages.push('error', 'Could not refresh the connections.');
    } finally {
        refreshing.value = false;
    }
}

function connectionMenu(profile: ConnectionProfile): MenuEntry[] {
    const busy = store.busy[profile.id] !== undefined;
    const connected = profile.state.status === 'connected';
    const manageHint = canManage.value ? undefined : 'Requires the “Manage connections” permission';

    return [
        connected
            ? { type: 'item', id: 'conn-disconnect', label: 'Disconnect', icon: Unplug, disabled: busy, action: () => void store.disconnect(profile.id) }
            : { type: 'item', id: 'conn-connect', label: 'Connect', icon: Plug, disabled: busy, action: () => void store.connect(profile.id) },
        { type: 'item', id: 'conn-reconnect', label: 'Reconnect', icon: RotateCw, disabled: busy, action: () => void store.reconnect(profile.id) },
        { type: 'item', id: 'conn-test', label: 'Test Connection', icon: PlugZap, disabled: busy, action: () => void store.test(profile.id) },
        { type: 'separator' },
        { type: 'item', id: 'conn-edit', label: 'Edit Connection…', icon: Pencil, unavailable: manageHint, disabled: busy, action: () => store.openEdit(profile.id) },
        { type: 'item', id: 'conn-duplicate', label: 'Duplicate', icon: CopyPlus, unavailable: manageHint, disabled: busy, action: () => void store.duplicate(profile.id) },
        { type: 'item', id: 'conn-delete', label: 'Delete', icon: Trash2, danger: true, unavailable: manageHint, disabled: busy, action: () => (store.pendingDelete = profile) },
    ];
}

function onTreeContextMenu(event: MouseEvent, node: ExplorerNode): void {
    const profile = profileOf(node);

    if (profile) {
        contextMenu.show(event, connectionMenu(profile));
        return;
    }

    contextMenu.show(event, [
        { type: 'item', id: 'node-refresh', label: 'Refresh', icon: RefreshCw, action: () => void tree.refresh(node) },
    ]);
}

function onBackgroundContextMenu(event: MouseEvent): void {
    if (event.defaultPrevented) {
        return;
    }

    contextMenu.show(event, [
        item(commands.newConnection),
        { type: 'separator' },
        { type: 'item', id: 'explorer-refresh', label: 'Refresh', icon: RefreshCw, action: () => void refresh() },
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
                    class="grid size-6 place-items-center rounded text-fg-muted hover:bg-hover hover:text-fg disabled:cursor-not-allowed disabled:opacity-40"
                    :disabled="!canManage"
                    :title="canManage ? 'New Connection' : `New Connection — ${commands.newConnection.unavailable}`"
                    aria-label="New connection"
                    data-testid="new-connection"
                    @click="store.openCreate()"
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
                @contextmenu="(event, node) => (event.preventDefault(), onTreeContextMenu(event, node))"
            />

            <p v-else-if="tree.query.value && store.items.length > 0" class="px-3 py-4 text-center text-[12px] text-fg-subtle">
                No loaded objects match “{{ tree.query.value }}”.
            </p>

            <div v-else class="flex flex-col items-center gap-2 px-4 py-8 text-center" data-testid="explorer-empty">
                <Cable class="size-8 text-fg-subtle" :stroke-width="1.25" />
                <p class="text-[12.5px] font-medium">No connections yet</p>
                <p v-if="canManage" class="text-[12px] leading-relaxed text-fg-muted">
                    Add a MySQL, MariaDB, PostgreSQL or SQLite connection to get started.
                </p>
                <p v-else class="text-[12px] leading-relaxed text-fg-muted">
                    Your role cannot create connections. Ask an administrator for access.
                </p>
                <button
                    v-if="canManage"
                    type="button"
                    class="mt-1 flex h-7 items-center gap-1.5 rounded bg-accent px-3 text-[12px] font-medium text-accent-fg hover:opacity-90"
                    @click="store.openCreate()"
                >
                    <Plus class="size-3.5" /> New Connection
                </button>
            </div>
        </div>

        <EngineStatusList :engines="engines" />

        <ConnectionDialog :engines="engines" />
        <ConfirmDeleteConnectionDialog />
    </aside>
</template>
