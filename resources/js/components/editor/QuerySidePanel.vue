<script setup lang="ts">
import { Ban, CircleCheck, CircleX, FileText, LoaderCircle, RefreshCw, Search, Trash2, X } from 'lucide-vue-next';
import { computed, onMounted, ref, watch } from 'vue';
import { useContextMenu } from '@/composables/useContextMenu';
import { queryApi } from '@/services/query';
import { ApiError } from '@/services/http';
import { useConnectionsStore } from '@/stores/connections';
import { useMessagesStore } from '@/stores/messages';
import type { HistoryEntry, SavedQuery } from '@/types/query';

const props = defineProps<{
    view: 'history' | 'saved';
    connectionId: number | null;
    /** Bumped by the tab after each run / save, to reload the list. */
    revision: number;
}>();

const emit = defineEmits<{
    'update:view': [view: 'history' | 'saved'];
    close: [];
    /** Put SQL into the current editor (replacing the selection). */
    insert: [sql: string];
    /** Open SQL in a new query tab. */
    openSql: [options: { sql: string; connectionId: number | null; database: string | null }];
    openSaved: [query: SavedQuery];
}>();

const messages = useMessagesStore();
const connections = useConnectionsStore();
const contextMenu = useContextMenu();

const search = ref('');
const onlyThisConnectionChoice = ref(true);
/** Without a connection on the tab, the filter does not apply. */
const onlyThisConnection = computed({
    get: () => onlyThisConnectionChoice.value && props.connectionId !== null,
    set: (value: boolean) => (onlyThisConnectionChoice.value = value),
});
let historyRequest = 0;
const loading = ref(false);
const error = ref<string | null>(null);

const history = ref<HistoryEntry[]>([]);
const historyPage = ref(1);
const historyLastPage = ref(1);
const historyTotal = ref(0);
const saved = ref<SavedQuery[]>([]);

const filteredSaved = computed(() => {
    const needle = search.value.trim().toLowerCase();

    return needle === '' ? saved.value : saved.value.filter((query) => query.name.toLowerCase().includes(needle));
});

function failure(caught: unknown, fallback: string): string {
    return caught instanceof ApiError ? caught.message : fallback;
}

async function loadHistory(page = 1): Promise<void> {
    const request = ++historyRequest;
    loading.value = true;
    error.value = null;

    try {
        const result = await queryApi.history({
            connectionId: onlyThisConnection.value ? props.connectionId : null,
            search: search.value.trim(),
            page,
        });

        // A newer search or filter was sent meanwhile: its answer wins.
        if (request !== historyRequest) {
            return;
        }

        history.value = page === 1 ? result.data : [...history.value, ...result.data];
        historyPage.value = result.meta.page;
        historyLastPage.value = result.meta.lastPage;
        historyTotal.value = result.meta.total;
    } catch (caught) {
        if (request === historyRequest) {
            error.value = failure(caught, 'Could not load the query history.');
        }
    } finally {
        if (request === historyRequest) {
            loading.value = false;
        }
    }
}

async function loadSaved(): Promise<void> {
    loading.value = true;
    error.value = null;

    try {
        saved.value = await queryApi.savedQueries();
    } catch (caught) {
        error.value = failure(caught, 'Could not load the saved scripts.');
    } finally {
        loading.value = false;
    }
}

function reload(): void {
    void (props.view === 'history' ? loadHistory() : loadSaved());
}

onMounted(reload);
watch(() => [props.view, props.revision, props.connectionId, onlyThisConnection.value], reload);

let searchTimer: number | undefined;
watch(search, () => {
    if (props.view === 'history') {
        window.clearTimeout(searchTimer);
        searchTimer = window.setTimeout(() => void loadHistory(), 300);
    }
});

/** History lists carry a preview; the full SQL is fetched on use. */
async function fullSql(entry: HistoryEntry): Promise<string | null> {
    try {
        const full = await queryApi.historyEntry(entry.id);

        if (full.sqlTruncated) {
            messages.push('warning', 'This history entry was stored truncated: only its beginning is available.');
        }

        return full.sql ?? '';
    } catch (caught) {
        messages.push('error', failure(caught, 'Could not load the history entry.'));

        return null;
    }
}

async function useEntry(entry: HistoryEntry, target: 'insert' | 'tab'): Promise<void> {
    const sql = await fullSql(entry);

    if (sql === null) {
        return;
    }

    if (target === 'insert') {
        emit('insert', sql);
    } else {
        emit('openSql', { sql, connectionId: entry.connectionId, database: entry.database });
    }
}

async function copyEntry(entry: HistoryEntry): Promise<void> {
    const sql = await fullSql(entry);

    if (sql !== null) {
        try {
            await navigator.clipboard.writeText(sql);
        } catch {
            messages.push('error', 'Could not copy: clipboard access was denied.');
        }
    }
}

async function removeEntry(entry: HistoryEntry): Promise<void> {
    try {
        await queryApi.deleteHistoryEntry(entry.id);
        history.value = history.value.filter((candidate) => candidate.id !== entry.id);
        historyTotal.value = Math.max(0, historyTotal.value - 1);
    } catch (caught) {
        messages.push('error', failure(caught, 'Could not delete the history entry.'));
    }
}

const confirmingClear = ref(false);

async function clearHistory(): Promise<void> {
    confirmingClear.value = false;

    try {
        await queryApi.clearHistory(onlyThisConnection.value ? props.connectionId : null);
        messages.push('info', 'Query history cleared.');
        await loadHistory();
    } catch (caught) {
        messages.push('error', failure(caught, 'Could not clear the history.'));
    }
}

function onHistoryMenu(event: MouseEvent, entry: HistoryEntry): void {
    contextMenu.show(event, [
        { type: 'item', id: 'history-insert', label: 'Insert into Editor', action: () => void useEntry(entry, 'insert') },
        { type: 'item', id: 'history-open', label: 'Open in New Query Tab', action: () => void useEntry(entry, 'tab') },
        { type: 'item', id: 'history-copy', label: 'Copy SQL', action: () => void copyEntry(entry) },
        { type: 'separator' },
        { type: 'item', id: 'history-delete', label: 'Delete', icon: Trash2, danger: true, action: () => void removeEntry(entry) },
    ]);
}

const pendingDelete = ref<SavedQuery | null>(null);

async function removeSaved(): Promise<void> {
    const query = pendingDelete.value;
    pendingDelete.value = null;

    if (!query) {
        return;
    }

    try {
        await queryApi.deleteSavedQuery(query.id);
        saved.value = saved.value.filter((candidate) => candidate.id !== query.id);
        messages.push('info', `Deleted the saved script “${query.name}”.`);
    } catch (caught) {
        messages.push('error', failure(caught, 'Could not delete the saved script.'));
    }
}

function connectionName(id: number | null, fallback?: string): string {
    return (id !== null ? connections.byId(id)?.name : undefined) ?? fallback ?? 'No connection';
}

function when(iso: string): string {
    const date = new Date(iso);

    return Number.isNaN(date.getTime()) ? '' : date.toLocaleString();
}
</script>

<template>
    <aside class="flex h-full min-h-0 flex-col border-l border-line bg-surface" aria-label="Query history and saved scripts">
        <header class="flex shrink-0 items-center gap-0.5 border-b border-line px-2">
            <button
                v-for="item in [
                    { id: 'history', label: 'History' },
                    { id: 'saved', label: 'Saved' },
                ] as const"
                :key="item.id"
                type="button"
                class="-mb-px border-b-2 px-2 py-1.5 text-[12px]"
                :class="view === item.id ? 'border-accent font-medium text-fg' : 'border-transparent text-fg-muted hover:text-fg'"
                :aria-pressed="view === item.id"
                @click="emit('update:view', item.id)"
            >
                {{ item.label }}
            </button>
            <button type="button" class="ml-auto rounded p-1 text-fg-muted hover:bg-hover hover:text-fg" title="Reload" @click="reload">
                <RefreshCw class="size-3.5" :class="loading ? 'animate-spin' : ''" />
            </button>
            <button type="button" class="rounded p-1 text-fg-muted hover:bg-hover hover:text-fg" title="Close panel" @click="emit('close')">
                <X class="size-3.5" />
            </button>
        </header>

        <div class="shrink-0 space-y-1.5 border-b border-line p-2">
            <label class="flex h-7 items-center gap-1.5 rounded border border-line bg-surface-2 px-2 focus-within:border-focus">
                <Search class="size-3.5 shrink-0 text-fg-subtle" />
                <input
                    v-model="search"
                    type="search"
                    class="min-w-0 flex-1 bg-transparent text-[12px] outline-none"
                    :placeholder="view === 'history' ? 'Search history…' : 'Filter saved scripts…'"
                    :aria-label="view === 'history' ? 'Search history' : 'Filter saved scripts'"
                />
            </label>
            <div v-if="view === 'history'" class="flex items-center justify-between text-[11.5px] text-fg-muted">
                <label class="flex items-center gap-1.5">
                    <input v-model="onlyThisConnection" type="checkbox" :disabled="connectionId === null" />
                    This connection only
                </label>
                <span v-if="!confirmingClear">
                    <button
                        type="button"
                        class="rounded px-1 hover:bg-hover hover:text-danger disabled:opacity-50"
                        :disabled="historyTotal === 0"
                        @click="confirmingClear = true"
                    >
                        Clear…
                    </button>
                </span>
                <span v-else class="flex items-center gap-1">
                    Clear {{ onlyThisConnection && connectionId !== null ? 'this connection’s' : 'all' }} history?
                    <button type="button" class="rounded bg-danger px-1.5 text-white" @click="clearHistory">Clear</button>
                    <button type="button" class="rounded px-1 hover:bg-hover" @click="confirmingClear = false">No</button>
                </span>
            </div>
        </div>

        <p v-if="error" class="px-3 py-2 text-[12px] text-danger" role="alert">{{ error }}</p>

        <div class="min-h-0 flex-1 overflow-auto">
            <template v-if="view === 'history'">
                <ul v-if="history.length > 0" data-testid="history-list">
                    <li
                        v-for="entry in history"
                        :key="entry.id"
                        class="cursor-pointer border-b border-line px-2.5 py-1.5 hover:bg-hover"
                        :title="`Double-click: insert into the editor\n${entry.errorMessage ?? ''}`"
                        @dblclick="useEntry(entry, 'insert')"
                        @contextmenu="onHistoryMenu($event, entry)"
                    >
                        <div class="flex items-center gap-1.5 text-[11px] text-fg-subtle">
                            <CircleCheck v-if="entry.status === 'success'" class="size-3 text-success" />
                            <Ban v-else-if="entry.status === 'cancelled'" class="size-3 text-warning" />
                            <CircleX v-else class="size-3 text-danger" />
                            <span class="truncate">{{ connectionName(entry.connectionId, entry.connectionName) }}<template v-if="entry.database"> · {{ entry.database }}</template></span>
                            <span class="ml-auto shrink-0">{{ entry.durationMs }} ms</span>
                        </div>
                        <code class="line-clamp-3 font-mono text-[11.5px] break-all whitespace-pre-wrap">{{ entry.preview }}</code>
                        <div class="text-[10.5px] text-fg-subtle">{{ when(entry.createdAt) }}</div>
                    </li>
                </ul>
                <p v-else-if="!loading" class="px-3 py-4 text-[12px] text-fg-muted">No queries in the history yet.</p>
                <button
                    v-if="historyPage < historyLastPage"
                    type="button"
                    class="m-2 h-7 w-[calc(100%-1rem)] rounded border border-line text-[12px] hover:bg-hover"
                    :disabled="loading"
                    @click="loadHistory(historyPage + 1)"
                >
                    Load more ({{ historyTotal - history.length }} left)
                </button>
            </template>

            <template v-else>
                <ul v-if="filteredSaved.length > 0" data-testid="saved-list">
                    <li
                        v-for="query in filteredSaved"
                        :key="query.id"
                        class="group flex cursor-pointer items-start gap-2 border-b border-line px-2.5 py-1.5 hover:bg-hover"
                        title="Open in a query tab"
                        @click="emit('openSaved', query)"
                    >
                        <FileText class="mt-0.5 size-3.5 shrink-0 text-fg-muted" />
                        <div class="min-w-0 flex-1">
                            <div class="truncate text-[12.5px]">{{ query.name }}</div>
                            <div class="truncate text-[11px] text-fg-subtle">
                                {{ connectionName(query.connectionId) }}<template v-if="query.database"> · {{ query.database }}</template>
                            </div>
                        </div>
                        <button
                            type="button"
                            class="invisible rounded p-0.5 text-fg-muted group-hover:visible hover:text-danger"
                            :title="`Delete “${query.name}”`"
                            @click.stop="pendingDelete = query"
                        >
                            <Trash2 class="size-3.5" />
                        </button>
                    </li>
                </ul>
                <p v-else-if="!loading" class="px-3 py-4 text-[12px] text-fg-muted">
                    {{ saved.length === 0 ? 'No saved scripts. Use Save (Ctrl+S) in a query tab.' : 'No saved script matches.' }}
                </p>
            </template>

            <p v-if="loading && (view === 'history' ? history.length === 0 : saved.length === 0)" class="flex items-center gap-2 px-3 py-4 text-[12px] text-fg-muted">
                <LoaderCircle class="size-3.5 animate-spin" /> Loading…
            </p>
        </div>

        <div v-if="pendingDelete" class="shrink-0 border-t border-line bg-surface-2 p-2 text-[12px]" role="alertdialog" aria-label="Delete saved script">
            <p>Delete the saved script <strong>{{ pendingDelete.name }}</strong>? This cannot be undone.</p>
            <div class="mt-1.5 flex justify-end gap-1.5">
                <button type="button" class="h-6 rounded border border-line px-2 hover:bg-hover" @click="pendingDelete = null">Cancel</button>
                <button type="button" class="h-6 rounded bg-danger px-2 font-medium text-white" @click="removeSaved">Delete</button>
            </div>
        </div>
    </aside>
</template>
