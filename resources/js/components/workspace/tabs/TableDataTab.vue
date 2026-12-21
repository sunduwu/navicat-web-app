<script setup lang="ts">
import {
    Check,
    ChevronFirst,
    ChevronLeft,
    ChevronRight,
    Download,
    Eye,
    Filter,
    Hash,
    LoaderCircle,
    Lock,
    Plug,
    Plus,
    RefreshCw,
    Search,
    Table2,
    TableProperties,
    Trash2,
    Upload,
    TriangleAlert,
    Undo2,
    X,
} from 'lucide-vue-next';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import FilterBar from '@/components/datagrid/FilterBar.vue';
import TableDataGrid from '@/components/datagrid/TableDataGrid.vue';
import { useContextMenu } from '@/composables/useContextMenu';
import { useConnectionPermissions } from '@/composables/useConnectionPermissions';
import { useLoadWhenActive } from '@/composables/useLoadWhenActive';
import { dataParams, useObjectTabs } from '@/composables/useObjectTabs';
import { useRowChanges, type RowRef } from '@/composables/useRowChanges';
import { dataApi } from '@/services/data';
import { ApiError } from '@/services/http';
import { useConnectionsStore } from '@/stores/connections';
import { useExportsStore } from '@/stores/exports';
import { useImportsStore } from '@/stores/imports';
import { useMessagesStore } from '@/stores/messages';
import { useWorkspaceStore } from '@/stores/workspace';
import type { RowFilter, RowsQuery, SortClause, TableLocation, TablePage } from '@/types/data';
import type { ExportScope, RowKey } from '@/types/exports';
import type { CellValue, ResultColumnMeta } from '@/types/query';
import type { WorkspaceTab } from '@/types/workspace';
import { closedFeatureHint } from '@/utils/engines';
import { importHint } from '@/utils/importMenus';
import { downloadText, toCsv, toJson } from '@/utils/resultFormat';

const props = defineProps<{ tab: WorkspaceTab }>();

const PAGE_SIZES = [100, 500, 1000, 5000];

const store = useConnectionsStore();
const workspace = useWorkspaceStore();
const messages = useMessagesStore();
const exports = useExportsStore();
const imports = useImportsStore();
const contextMenu = useContextMenu();
const { openStructure } = useObjectTabs();

const params = computed(() => dataParams(props.tab.params));
const profile = computed(() => (params.value ? store.byId(params.value.connectionId) : undefined));
const location = computed<TableLocation | null>(() =>
    params.value ? { database: params.value.database, schema: params.value.schema, table: params.value.table } : null,
);
// Phase 9A: what this user may do on this connection (its share, not only the role).
const connectionPermissions = useConnectionPermissions(() => params.value?.connectionId);
const canExport = computed(() => connectionPermissions.can('data.export'));
const importHintText = computed(() => closedFeatureHint(profile.value?.type, 'import') ?? importHint('table', connectionPermissions.permissions.value));
/** Why server exports are not offered on this engine (Oracle: core only), or undefined. */
const serverExportHint = computed(() => closedFeatureHint(profile.value?.type, 'export') ?? undefined);

/** Imports that completed into this table; those since the rows were read offer a refresh. */
const importCount = computed(() => (params.value ? imports.changes(params.value.connectionId, params.value.database, params.value.schema, params.value.table) : 0));
const importsSeen = ref(importCount.value);

const data = shallowRef<TablePage | null>(null);
const loading = ref(false);
const error = ref<{ code: string; message: string } | null>(null);

const query = ref<RowsQuery>({ page: 1, perPage: 500, sort: [], filter: null, search: '' });
const searchText = ref('');
const showFilter = ref(false);
const total = ref<number | null>(null);
const counting = ref(false);

const grid = ref<InstanceType<typeof TableDataGrid> | null>(null);

const changes = useRowChanges({
    columns: () => data.value?.columns ?? [],
    rows: () => data.value?.rows ?? [],
    key: () => data.value?.key ?? null,
});

/** The change set being reviewed before it is applied. */
const review = ref<{ statements: string[]; rows: RowRef[] } | null>(null);
const applying = ref(false);
const applyError = ref<{ message: string; row: RowRef | null } | null>(null);
const confirmButton = ref<HTMLButtonElement | null>(null);

watch(review, async (value) => {
    if (value) {
        await nextTick();
        confirmButton.value?.focus();
    }
});

const isView = computed(() => params.value?.objectKind === 'view' || params.value?.objectKind === 'materialized_view' || data.value?.table.kind === 'view');
const editing = computed(() => data.value?.editing ?? { insert: false, update: false, delete: false, reason: null });
const readOnly = computed(() => !editing.value.insert && !editing.value.update && !editing.value.delete);
const busy = computed(() => loading.value || applying.value);
/** Paging, sorting, filtering and refreshing would drop pending edits. */
const locked = computed(() => changes.dirty.value || busy.value);
const activeConditions = computed(() => query.value.filter?.conditions.length ?? 0);
const firstRow = computed(() => (query.value.page - 1) * query.value.perPage + 1);
const shownRows = computed(() => data.value?.rows.length ?? 0);
const lockedHint = 'Apply or discard your changes first.';

const rangeLabel = computed(() => {
    if (!data.value) {
        return '';
    }

    if (shownRows.value === 0) {
        return query.value.page > 1 ? 'No more rows' : 'No rows';
    }

    return `Rows ${firstRow.value.toLocaleString()}–${(firstRow.value + shownRows.value - 1).toLocaleString()}`;
});

const totalLabel = computed(() => {
    if (total.value !== null) {
        return `of ${total.value.toLocaleString()}`;
    }

    const estimate = data.value?.rowEstimate;
    const filtered = activeConditions.value > 0 || query.value.search !== '';

    return estimate !== null && estimate !== undefined && !filtered ? `of ~${estimate.toLocaleString()}` : '';
});

let requestId = 0;

async function load(refresh = false): Promise<void> {
    const target = location.value;
    importsSeen.value = importCount.value;

    if (!params.value || !target) {
        error.value = { code: 'invalid_tab', message: 'This tab no longer points to a valid object. Close it and open the object again.' };

        return;
    }

    if (!profile.value) {
        error.value = { code: 'not_found', message: 'The connection of this tab no longer exists.' };

        return;
    }

    const id = ++requestId;
    loading.value = true;
    error.value = null;

    try {
        const page = await dataApi.rows(params.value.connectionId, target, query.value, refresh);

        if (id !== requestId) {
            return;
        }

        changes.reset();
        applyError.value = null;
        data.value = page;
        query.value.perPage = page.perPage;
    } catch (caught) {
        if (id !== requestId) {
            return;
        }

        const apiError = caught instanceof ApiError ? caught : null;
        error.value = { code: apiError?.code ?? 'unexpected', message: apiError?.message ?? 'Could not load the rows.' };

        if (apiError?.code === 'not_connected') {
            await store.refreshOne(params.value.connectionId);
        }
    } finally {
        if (id === requestId) {
            loading.value = false;
        }
    }
}

/** Reload with a changed query (back to page 1 unless paging). */
function reload(change: Partial<RowsQuery>, keepTotal = false): void {
    if (locked.value) {
        return;
    }

    query.value = { ...query.value, page: 1, ...change };

    if (!keepTotal) {
        total.value = null;
    }

    void load();
}

function goToPage(page: number): void {
    reload({ page: Math.max(1, page) }, true);
}

function refresh(): void {
    if (!locked.value) {
        total.value = null;
        void load(true);
    }
}

/** Header click: ascending, descending, then the table's natural order. */
function toggleSort(column: string): void {
    const current = query.value.sort.find((sort) => sort.column === column);
    const next: SortClause[] = !current ? [{ column, direction: 'asc' }] : current.direction === 'asc' ? [{ column, direction: 'desc' }] : [];

    reload({ sort: next }, true);
}

function applyFilter(filter: RowFilter): void {
    reload({ filter: filter.conditions.length > 0 ? filter : null });
}

function filterBy(column: string, value: string | null): void {
    const conditions = [...(query.value.filter?.conditions ?? []).filter((condition) => condition.column !== column)];
    conditions.push(value === null ? { column, operator: 'is_null' } : { column, operator: 'eq', value });
    showFilter.value = true;
    reload({ filter: { matchAll: query.value.filter?.matchAll ?? true, conditions } });
}

function search(): void {
    reload({ search: searchText.value.trim() });
}

function clearSearch(): void {
    searchText.value = '';

    if (query.value.search !== '') {
        reload({ search: '' });
    }
}

async function count(): Promise<void> {
    if (!params.value || !location.value || counting.value) {
        return;
    }

    counting.value = true;

    try {
        total.value = await dataApi.count(params.value.connectionId, location.value, query.value);
    } catch (caught) {
        messages.push('error', caught instanceof ApiError ? caught.message : 'Could not count the rows.');
    } finally {
        counting.value = false;
    }
}

async function connect(): Promise<void> {
    if (profile.value && (await store.connect(profile.value.id))) {
        await load();
    }
}

/* ----- Editing ----- */

function addRow(): void {
    if (!editing.value.insert || busy.value) {
        return;
    }

    grid.value?.stopEditing();
    grid.value?.focusRow(changes.addRow());
}

function deleteRows(rows: RowRef[]): void {
    const allowed = rows.filter((row) => (row.kind === 'new' ? true : editing.value.delete));

    if (allowed.length > 0) {
        changes.deleteRows(allowed);
    }
}

function deleteSelected(): void {
    const rows = grid.value?.selected() ?? [];

    if (rows.length === 0) {
        messages.push('info', 'Select the rows to delete first (click a row, Shift/Ctrl+click for more).');

        return;
    }

    deleteRows(rows);
}

function discard(): void {
    grid.value?.stopEditing();
    changes.reset();
    applyError.value = null;
}

/** Shows the SQL the pending changes will run, for review. */
async function preview(): Promise<void> {
    grid.value?.stopEditing();

    const set = changes.changes();

    if (!params.value || !location.value || set.changes.length === 0 || applying.value) {
        return;
    }

    applying.value = true;
    applyError.value = null;

    try {
        review.value = { statements: await dataApi.preview(params.value.connectionId, location.value, set.changes), rows: set.rows };
    } catch (caught) {
        showFailure(caught, set.rows);
    } finally {
        applying.value = false;
    }
}

async function apply(): Promise<void> {
    const set = changes.changes();

    if (!params.value || !location.value || set.changes.length === 0) {
        review.value = null;

        return;
    }

    applying.value = true;

    try {
        const result = await dataApi.apply(params.value.connectionId, location.value, set.changes);
        const parts = [
            result.inserted > 0 ? `${result.inserted} inserted` : null,
            result.updated > 0 ? `${result.updated} updated` : null,
            result.deleted > 0 ? `${result.deleted} deleted` : null,
        ].filter((part) => part !== null);

        review.value = null;
        messages.push('success', `Saved ${params.value.table}: ${parts.join(', ')} (${result.timeMs} ms).`);
        changes.reset();
        total.value = null;
        await load();
    } catch (caught) {
        review.value = null;
        showFailure(caught, set.rows);
    } finally {
        applying.value = false;
    }
}

function showFailure(caught: unknown, rows: RowRef[]): void {
    const apiError = caught instanceof ApiError ? caught : null;
    const index = apiError?.details.index;
    const row = typeof index === 'number' ? (rows[index] ?? null) : null;

    applyError.value = { message: apiError?.message ?? 'The changes could not be saved.', row };

    if (row) {
        grid.value?.focusRow(row, false);
    }
}

/* ----- Export ----- */

function exportRows(event: MouseEvent): void {
    const page = data.value;

    const tab = params.value;

    if (!page || !tab) {
        return;
    }

    const selected = (grid.value?.selected() ?? []).flatMap((row) => (row.kind === 'existing' ? [row.index] : []));
    const rows: CellValue[][] = selected.length > 0 ? selected.map((index) => page.rows[index] ?? []) : page.rows;
    const what = selected.length > 0 ? `${selected.length} Selected Row${selected.length > 1 ? 's' : ''}` : 'This Page';
    const columns: ResultColumnMeta[] = page.columns.map((column) => ({ name: column.name, type: column.dataType }));
    const name = tab.table.replace(/[^\w.-]+/g, '_');
    const keys = selected.map((index) => changes.keyOf(index));
    // The server reads the rows itself: it gets the view and the keys, never the pending edits.
    const openDialog = (scope?: ExportScope): void =>
        exports.openDialog({
            kind: 'table',
            connectionId: tab.connectionId,
            database: tab.database,
            schema: tab.schema,
            table: tab.table,
            isView: isView.value,
            columns: page.columns.map((column) => column.name),
            view: { sort: query.value.sort, filter: query.value.filter, search: query.value.search },
            selectedRows: selected.length,
            selectedKeys: keys.every((key): key is RowKey => key !== null) ? keys : null,
            ...(scope ? { scope } : {}),
        });

    contextMenu.show(event, [
        { type: 'heading', label: `Export ${what} (saved values)` },
        { type: 'item', id: 'export-csv', label: 'CSV', disabled: rows.length === 0, action: () => downloadText(`${name}.csv`, toCsv(columns, rows), 'text/csv;charset=utf-8') },
        { type: 'item', id: 'export-json', label: 'JSON', disabled: rows.length === 0, action: () => downloadText(`${name}.json`, toJson(columns, rows), 'application/json') },
        { type: 'separator' },
        { type: 'heading', label: 'Export on the Server' },
        { type: 'item', id: 'export-all', label: 'All Rows…', unavailable: serverExportHint.value, action: () => openDialog('all') },
        { type: 'item', id: 'export-more', label: 'More Formats…', unavailable: serverExportHint.value, action: () => openDialog() },
    ]);
}

/* ----- Lifecycle ----- */

useLoadWhenActive(() => props.tab, load);

watch(
    () => profile.value?.state.status,
    (status) => {
        if (status === 'connected' && error.value?.code === 'not_connected') {
            void load();
        }
    },
);

function onBeforeUnload(event: BeforeUnloadEvent): void {
    if (changes.dirty.value) {
        event.preventDefault();
    }
}

onMounted(() => {
    workspace.setCloseGuard(props.tab.id, () =>
        changes.dirty.value ? `“${props.tab.title}” has ${changes.count.value} unsaved row change${changes.count.value > 1 ? 's' : ''}. Close it and discard them?` : null,
    );
    window.addEventListener('beforeunload', onBeforeUnload);
});

onBeforeUnmount(() => {
    workspace.setCloseGuard(props.tab.id, null);
    window.removeEventListener('beforeunload', onBeforeUnload);
});

function onKeydown(event: KeyboardEvent): void {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
        event.preventDefault();
        void preview();
    }
}
</script>

<template>
    <div class="flex h-full min-h-0 flex-col" data-testid="data-tab" @keydown="onKeydown">
        <header class="flex shrink-0 items-center gap-2 border-b border-line px-3 py-1.5">
            <component :is="isView ? Eye : Table2" class="size-4 shrink-0 text-fg-muted" />
            <div class="min-w-0">
                <h1 class="truncate text-[13px] font-semibold">
                    {{ params?.schema ? `${params.schema}.` : '' }}{{ params?.table ?? tab.title }}
                </h1>
                <p class="truncate text-[11px] text-fg-muted">
                    {{ isView ? 'View' : 'Table' }}
                    <template v-if="profile"> · {{ profile.name }}</template>
                    <template v-if="params"> · {{ params.database }}</template>
                </p>
            </div>
            <button
                v-if="params"
                type="button"
                class="ml-auto flex h-7 items-center gap-1.5 rounded border border-line px-2.5 text-[12px] hover:bg-hover"
                title="Columns, indexes and foreign keys"
                @click="openStructure({ connectionId: params.connectionId, database: params.database, schema: params.schema, object: params.table, objectKind: params.objectKind ?? 'table' })"
            >
                <TableProperties class="size-3.5" /> Structure
            </button>
        </header>

        <!-- Toolbar -->
        <div class="flex shrink-0 flex-wrap items-center gap-1 border-b border-line bg-surface-2 px-2 py-1 text-[12px]" role="toolbar" aria-label="Data">
            <button
                type="button"
                class="flex h-6 items-center gap-1 rounded px-2 hover:bg-hover disabled:opacity-40"
                :disabled="locked"
                :title="changes.dirty.value ? lockedHint : 'Reload the rows'"
                @click="refresh"
            >
                <RefreshCw class="size-3.5" :class="loading ? 'animate-spin' : ''" /> Refresh
            </button>
            <span class="mx-1 h-4 w-px bg-line" />
            <button
                type="button"
                class="flex h-6 items-center gap-1 rounded px-2 hover:bg-hover disabled:opacity-40"
                :disabled="!editing.insert || busy"
                :title="editing.insert ? 'Add a row' : (editing.reason ?? 'Rows cannot be added here.')"
                @click="addRow"
            >
                <Plus class="size-3.5" /> Add Row
            </button>
            <button
                type="button"
                class="flex h-6 items-center gap-1 rounded px-2 hover:bg-hover disabled:opacity-40"
                :disabled="!(editing.delete || editing.insert) || busy"
                :title="editing.delete ? 'Mark the selected rows for deletion (Ctrl+Delete)' : (editing.reason ?? 'Rows cannot be deleted here.')"
                @click="deleteSelected"
            >
                <Trash2 class="size-3.5" /> Delete
            </button>
            <button
                type="button"
                class="flex h-6 items-center gap-1 rounded px-2 font-medium disabled:opacity-40"
                :class="changes.dirty.value ? 'bg-accent text-accent-fg hover:opacity-90' : 'hover:bg-hover'"
                :disabled="!changes.dirty.value || busy"
                title="Review the SQL and apply the changes in one transaction (Ctrl+S)"
                data-testid="apply-changes"
                @click="preview"
            >
                <LoaderCircle v-if="applying" class="size-3.5 animate-spin" />
                <Check v-else class="size-3.5" /> Apply<template v-if="changes.dirty.value"> ({{ changes.count.value }})</template>
            </button>
            <button
                type="button"
                class="flex h-6 items-center gap-1 rounded px-2 hover:bg-hover disabled:opacity-40"
                :disabled="!changes.dirty.value || busy"
                title="Discard all pending changes"
                @click="discard"
            >
                <Undo2 class="size-3.5" /> Discard
            </button>
            <span class="mx-1 h-4 w-px bg-line" />
            <button
                type="button"
                class="flex h-6 items-center gap-1 rounded px-2 hover:bg-hover disabled:opacity-40"
                :class="showFilter || activeConditions > 0 ? 'text-accent' : ''"
                :aria-pressed="showFilter"
                :disabled="!data"
                title="Filter rows"
                @click="showFilter = !showFilter"
            >
                <Filter class="size-3.5" /> Filter<template v-if="activeConditions > 0"> ({{ activeConditions }})</template>
            </button>
            <form class="flex items-center" role="search" @submit.prevent="search">
                <div class="relative">
                    <Search class="pointer-events-none absolute top-1/2 left-1.5 size-3 -translate-y-1/2 text-fg-subtle" />
                    <input
                        v-model="searchText"
                        type="text"
                        maxlength="500"
                        class="h-6 w-48 rounded border border-line bg-surface pr-5 pl-5.5 text-[12px]"
                        placeholder="Search all columns"
                        aria-label="Search all columns"
                        :disabled="locked || !data"
                        :title="changes.dirty.value ? lockedHint : 'Rows with the text in any column (Enter)'"
                        @keydown.escape.stop="clearSearch"
                    />
                    <button
                        v-if="searchText !== '' || query.search !== ''"
                        type="button"
                        class="absolute top-1/2 right-1 -translate-y-1/2 text-fg-subtle hover:text-fg"
                        title="Clear the search"
                        :disabled="locked"
                        @click="clearSearch"
                    >
                        <X class="size-3" />
                    </button>
                </div>
            </form>
            <button
                v-if="canExport"
                type="button"
                class="flex h-6 items-center gap-1 rounded px-2 hover:bg-hover disabled:opacity-40"
                :disabled="!data"
                title="Export the selected rows, this page or the whole table"
                @click="exportRows"
            >
                <Download class="size-3.5" /> Export
            </button>
            <button
                v-if="!isView && params"
                type="button"
                class="flex h-6 items-center gap-1 rounded px-2 hover:bg-hover disabled:opacity-40"
                :disabled="importHintText !== undefined"
                :title="importHintText ?? 'Import rows from a file into this table'"
                @click="imports.openWizard({ kind: 'table', connectionId: params.connectionId, database: params.database, schema: params.schema, table: params.table })"
            >
                <Upload class="size-3.5" /> Import
            </button>
            <span v-if="readOnly && data" class="ml-1 flex items-center gap-1 text-fg-subtle" :title="editing.reason ?? ''">
                <Lock class="size-3" /> Read-only
            </span>
            <span v-else-if="editing.reason && data" class="ml-1 max-w-80 truncate text-fg-subtle" :title="editing.reason">{{ editing.reason }}</span>
        </div>

        <p v-if="importCount > importsSeen && data" class="flex shrink-0 items-center gap-2 border-b border-line bg-accent/10 px-3 py-1 text-[12px]" role="status" data-testid="imported">
            Rows were imported into this table since it was read.
            <button type="button" class="flex h-6 items-center gap-1 rounded border border-line bg-surface px-2 hover:bg-hover" :disabled="locked" @click="refresh">
                <RefreshCw class="size-3.5" /> Refresh
            </button>
        </p>

        <FilterBar
            v-if="showFilter && data"
            :columns="data.columns"
            :filter="query.filter ?? { matchAll: true, conditions: [] }"
            :disabled="locked"
            @apply="applyFilter"
            @close="showFilter = false"
        />

        <div v-if="applyError" class="flex shrink-0 items-start gap-2 border-b border-line bg-danger/10 px-3 py-1.5 text-[12px]" role="alert">
            <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-danger" />
            <p class="min-w-0 flex-1 break-words">
                Nothing was saved. {{ applyError.message.replace(/[\s.]*$/, '.') }}
                <template v-if="applyError.row"> The row is highlighted.</template>
            </p>
            <button type="button" class="text-fg-muted hover:text-fg" title="Dismiss" @click="applyError = null"><X class="size-3.5" /></button>
        </div>

        <div v-if="error" class="flex flex-col items-center gap-2 px-6 py-10 text-center" role="alert">
            <TriangleAlert class="size-7 text-danger" :stroke-width="1.5" />
            <p class="max-w-md text-[12.5px]">{{ error.message }}</p>
            <button
                v-if="error.code === 'not_connected' && profile"
                type="button"
                class="mt-1 flex h-7 items-center gap-1.5 rounded bg-accent px-3 text-[12px] font-medium text-accent-fg hover:opacity-90"
                :disabled="store.busy[profile.id] !== undefined"
                @click="connect"
            >
                <Plug class="size-3.5" /> Connect to {{ profile.name }}
            </button>
            <button v-else-if="data" type="button" class="mt-1 h-7 rounded border border-line px-3 text-[12px] hover:bg-hover" @click="load()">Try Again</button>
        </div>

        <div v-else-if="!data" class="flex items-center justify-center gap-2 py-10 text-[12.5px] text-fg-muted">
            <LoaderCircle class="size-4 animate-spin" /> Loading rows…
        </div>

        <div v-else class="relative min-h-0 flex-1">
            <TableDataGrid
                ref="grid"
                :columns="data.columns"
                :rows="data.rows"
                :changes="changes"
                :editing="editing"
                :order-by="data.orderBy"
                :first-row-number="firstRow"
                :can-sort="!locked"
                :failed-row="applyError?.row ?? null"
                @sort="toggleSort"
                @filter-by="filterBy"
                @delete-rows="deleteRows"
            />
            <div v-if="loading" class="absolute inset-0 grid place-items-center bg-surface/40">
                <LoaderCircle class="size-5 animate-spin text-fg-muted" />
            </div>
        </div>

        <!-- Paging -->
        <footer v-if="data" class="flex h-7 shrink-0 items-center gap-1 border-t border-line bg-surface-2 px-2 text-[11.5px] text-fg-muted">
            <button
                type="button"
                class="rounded p-0.5 hover:bg-hover hover:text-fg disabled:opacity-40"
                :disabled="locked || query.page === 1"
                title="First page"
                aria-label="First page"
                @click="goToPage(1)"
            >
                <ChevronFirst class="size-3.5" />
            </button>
            <button
                type="button"
                class="rounded p-0.5 hover:bg-hover hover:text-fg disabled:opacity-40"
                :disabled="locked || query.page === 1"
                title="Previous page"
                aria-label="Previous page"
                @click="goToPage(query.page - 1)"
            >
                <ChevronLeft class="size-3.5" />
            </button>
            <span class="px-1 tabular-nums" data-testid="page-label">Page {{ query.page }}</span>
            <button
                type="button"
                class="rounded p-0.5 hover:bg-hover hover:text-fg disabled:opacity-40"
                :disabled="locked || !data.hasMore"
                title="Next page"
                aria-label="Next page"
                @click="goToPage(query.page + 1)"
            >
                <ChevronRight class="size-3.5" />
            </button>
            <select
                class="ml-1 h-5 rounded border border-line bg-surface px-1 text-[11.5px]"
                aria-label="Rows per page"
                :value="query.perPage"
                :disabled="locked"
                @change="reload({ perPage: Number(($event.target as HTMLSelectElement).value) })"
            >
                <option v-for="size in PAGE_SIZES" :key="size" :value="size">{{ size }} / page</option>
            </select>
            <span class="ml-2 tabular-nums">{{ rangeLabel }} {{ totalLabel }}</span>
            <button
                type="button"
                class="flex items-center gap-0.5 rounded px-1 hover:bg-hover hover:text-fg disabled:opacity-40"
                :disabled="counting || busy"
                title="Count the matching rows exactly (may be slow on big tables)"
                @click="count"
            >
                <LoaderCircle v-if="counting" class="size-3 animate-spin" />
                <Hash v-else class="size-3" /> Count
            </button>
            <span v-if="changes.dirty.value" class="ml-2 text-accent">{{ changes.count.value }} pending change{{ changes.count.value > 1 ? 's' : '' }}</span>
            <span class="ml-auto tabular-nums">{{ data.timeMs }} ms</span>
        </footer>

        <!-- Review dialog -->
        <div
            v-if="review"
            class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4"
            @keydown.escape="review = null"
            @mousedown.self="review = null"
        >
            <div
                role="dialog"
                aria-modal="true"
                aria-labelledby="apply-changes-title"
                class="flex max-h-[80vh] w-full max-w-[760px] flex-col rounded-md border border-line-strong bg-surface-2 shadow-2xl"
            >
                <div class="border-b border-line px-4 py-3">
                    <h2 id="apply-changes-title" class="text-[13px] font-semibold">Apply {{ review.statements.length }} change{{ review.statements.length > 1 ? 's' : '' }}?</h2>
                    <p class="mt-0.5 text-[12px] text-fg-muted">
                        These statements run in one transaction: if any fails, none is applied. Each must change exactly one row.
                    </p>
                </div>
                <pre
                    class="min-h-0 flex-1 overflow-auto bg-surface px-4 py-3 font-mono text-[12px] whitespace-pre-wrap"
                    data-testid="changes-preview"
                    >{{ review.statements.map((statement) => (statement.trimEnd().endsWith(';') ? statement : `${statement};`)).join('\n') }}</pre
                >
                <div class="flex justify-end gap-2 border-t border-line px-4 py-3 text-[12.5px]">
                    <button type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" :disabled="applying" @click="review = null">
                        Back to Editing
                    </button>
                    <button
                        type="button"
                        class="flex h-7 items-center gap-1.5 rounded bg-accent px-3 font-medium text-accent-fg hover:opacity-90 disabled:opacity-50"
                        ref="confirmButton"
                        :disabled="applying"
                        data-testid="confirm-apply"
                        @click="apply"
                    >
                        <LoaderCircle v-if="applying" class="size-3.5 animate-spin" /> Apply Changes
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
