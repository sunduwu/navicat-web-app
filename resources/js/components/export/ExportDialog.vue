<script setup lang="ts">
import { LoaderCircle, TriangleAlert } from 'lucide-vue-next';
import { computed, nextTick, onMounted, reactive, ref } from 'vue';
import TableChecklist from '@/components/export/TableChecklist.vue';
import { explorerApi } from '@/services/explorer';
import { ApiError } from '@/services/http';
import { useConnectionsStore } from '@/stores/connections';
import { useExportsStore } from '@/stores/exports';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ExportFormat, ExportPayload, ExportScope, ExportSourcePayload, ExportTarget } from '@/types/exports';

/**
 * What to export and how. The file is written by the server in the background; the
 * Exports tab, opened by Start Export, shows its progress.
 */
const props = defineProps<{ target: ExportTarget }>();
const emit = defineEmits<{ close: [] }>();

const FORMAT_KEY = 'dbstudio.export.format';
const FORMATS: { value: ExportFormat; label: string }[] = [
    { value: 'csv', label: 'CSV' },
    { value: 'txt', label: 'TXT (tab-separated)' },
    { value: 'json', label: 'JSON' },
    { value: 'sql', label: 'SQL' },
    { value: 'xlsx', label: 'Excel (XLSX)' },
    { value: 'xml', label: 'XML' },
];

/** The PHP extension the worker needs to read from each engine. */
const DRIVER_EXTENSIONS: Record<string, string> = { mysql: 'pdo_mysql', mariadb: 'pdo_mysql', pgsql: 'pdo_pgsql', sqlite: 'pdo_sqlite' };

const exports = useExportsStore();
const connections = useConnectionsStore();
const workspace = useWorkspaceStore();

const target = props.target;
const table = target.kind === 'table' ? target : null;
const form = ref<HTMLFormElement | null>(null);
const starting = ref(false);
const error = ref<string | null>(null);

/* ----- Rows ----- */

const selectedRows = table?.selectedRows ?? 0;
const canExportSelected = selectedRows > 0 && !!table?.selectedKeys?.length;
const hasFilter = (table?.view?.filter?.conditions.length ?? 0) > 0 || !!table?.view?.search;
const scope = ref<ExportScope>(table?.scope ?? (canExportSelected ? 'selected' : hasFilter ? 'filter' : 'all'));

/* ----- Columns or tables ----- */

const columns = ref<string[] | null>(table?.columns ?? null);
const excluded = ref(new Set<string>());
const columnsError = ref<string | null>(null);
const tables = ref<string[]>([]);

onMounted(async () => {
    await nextTick();
    form.value?.querySelector<HTMLElement>('select, input')?.focus();

    if (!table || columns.value) {
        return;
    }

    try {
        columns.value = (await explorerApi.structure(table.connectionId, table.database, table.schema, table.table)).columns.map((column) => column.name);
    } catch (caught) {
        columnsError.value = caught instanceof ApiError ? caught.message : 'Could not read the columns.';
    }
});

/* ----- Format ----- */

/** Why the worker cannot write a format; null when it can, or when no worker has said so. */
function unavailable(value: ExportFormat): string | null {
    const severalFiles = tables.value.length > 1 && value !== 'sql';

    return (value === 'xlsx' || severalFiles) && exports.worker.status !== 'offline' && !exports.worker.extensions.includes('zip')
        ? `${severalFiles ? 'several files need' : 'needs'} PHP's zip extension in the worker`
        : null;
}

const remembered = FORMATS.find((entry) => entry.value === localStorage.getItem(FORMAT_KEY))?.value ?? 'csv';
const chosenFormat = ref<ExportFormat>(remembered);
/** The chosen format, or the first one that can be written. */
const format = computed<ExportFormat>({
    get: () => (unavailable(chosenFormat.value) === null ? chosenFormat.value : (FORMATS.find((entry) => unavailable(entry.value) === null)?.value ?? 'csv')),
    set: (value) => (chosenFormat.value = value),
});

const options = reactive({
    header: true,
    encoding: 'utf-8',
    delimiter: ',',
    nullText: '',
    protectFormulas: true,
    layout: 'array',
    content: 'structure_and_data',
    dropTables: false,
    targetTable: '',
});

/** Views have no structure to export. */
const asksContent = computed(() => format.value === 'sql' && target.kind !== 'query' && !table?.isView);
const content = computed(() => (asksContent.value ? options.content : 'data'));
/** A table's structure is always whole, so its rows are too. */
const wholeTable = computed(() => format.value === 'sql' && content.value !== 'data');
const asksText = computed(() => format.value === 'csv' || format.value === 'txt');

function formatOptions(): ExportPayload['options'] {
    const { header, encoding, delimiter, nullText, protectFormulas, layout, dropTables, targetTable } = options;

    switch (format.value) {
        case 'csv':
            return { header, encoding, delimiter, nullText, protectFormulas };
        case 'txt':
            return { header, encoding };
        case 'json':
            return { layout };
        case 'sql':
            if (target.kind === 'query') {
                return { targetTable: targetTable.trim() };
            }

            return content.value === 'data' ? { content: 'data' } : { content: content.value, dropTables };
        case 'xlsx':
            return { header };
        case 'xml':
            return {};
    }
}

/* ----- Start ----- */

const chosenColumns = computed(() => columns.value?.filter((name) => !excluded.value.has(name)) ?? null);

/** The driver a running worker lacks for this connection. */
const missingDriver = computed(() => {
    const extension = DRIVER_EXTENSIONS[connections.byId(target.connectionId)?.type ?? ''];

    return extension !== undefined && exports.worker.status !== 'offline' && !exports.worker.extensions.includes(extension) ? extension : null;
});

const problem = computed(() => {
    if (missingDriver.value) {
        return `The export worker cannot read this database: its PHP lacks ${missingDriver.value}.`;
    }

    if (target.kind === 'tables' && tables.value.length === 0) {
        return 'Choose at least one table.';
    }

    if (!wholeTable.value && chosenColumns.value?.length === 0) {
        return 'Choose at least one column.';
    }

    return target.kind === 'query' && format.value === 'sql' && options.targetTable.trim() === '' ? 'Enter the table name for the INSERT statements.' : null;
});

function source(): ExportSourcePayload {
    if (target.kind === 'query') {
        return { kind: 'query', sql: target.sql, name: target.name };
    }

    if (target.kind === 'tables') {
        return { kind: 'tables', tables: tables.value };
    }

    const { view } = target;
    const common = {
        table: target.table,
        ...(!wholeTable.value && excluded.value.size > 0 && chosenColumns.value ? { columns: chosenColumns.value } : {}),
        ...(view && view.sort.length > 0 ? { sort: view.sort } : {}),
    };

    if (scope.value === 'selected') {
        return { kind: 'rows', ...common, keys: target.selectedKeys ?? [] };
    }

    return {
        kind: 'table',
        ...common,
        ...(scope.value === 'filter' && view?.filter && view.filter.conditions.length > 0 ? { filter: view.filter } : {}),
        ...(scope.value === 'filter' && view?.search ? { search: view.search } : {}),
    };
}

async function start(): Promise<void> {
    if (starting.value || problem.value) {
        return;
    }

    starting.value = true;
    error.value = null;

    try {
        await exports.start(target.connectionId, {
            database: target.database,
            ...(target.kind === 'query' ? {} : { schema: target.schema }),
            format: format.value,
            source: source(),
            options: formatOptions(),
        });
        localStorage.setItem(FORMAT_KEY, format.value);
        workspace.open('exports');
        emit('close');
    } catch (caught) {
        const apiError = caught instanceof ApiError ? caught : null;
        error.value = Object.values(apiError?.fieldErrors ?? {})[0]?.[0] ?? apiError?.message ?? 'The export could not be started.';
    } finally {
        starting.value = false;
    }
}

function setColumn(name: string, on: boolean): void {
    excluded.value[on ? 'delete' : 'add'](name);
}

const connectionName = computed(() => connections.byId(target.connectionId)?.name);
const title = computed(() => {
    switch (target.kind) {
        case 'query':
            return `Export — ${target.name}`;
        case 'tables':
            return `Export Tables — ${[target.database, target.schema].filter(Boolean).join('.')}`;
        default:
            return `Export — ${[target.schema ?? target.database, target.table].join('.')}`;
    }
});
</script>

<template>
    <div class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape="!starting && emit('close')" @mousedown.self="!starting && emit('close')">
        <form
            ref="form"
            role="dialog"
            aria-modal="true"
            aria-labelledby="export-title"
            class="flex max-h-[85vh] w-full max-w-[600px] flex-col rounded-md border border-line-strong bg-surface-2 shadow-2xl"
            data-testid="export-dialog"
            novalidate
            @submit.prevent="start"
        >
            <div class="border-b border-line px-4 py-3">
                <h2 id="export-title" class="truncate text-[13px] font-semibold" :title="title">{{ title }}</h2>
                <p class="mt-0.5 truncate text-[12px] text-fg-muted">
                    {{ [connectionName, target.database].filter(Boolean).join(' · ') }}
                </p>
            </div>

            <div class="min-h-0 flex-1 space-y-3 overflow-auto px-4 py-3 text-[12.5px]">
                <p v-if="target.kind === 'query'" class="text-fg-muted">
                    The statement runs again on the server, on its own and read-only, and every row it returns is written. Variables, temporary tables and USE from the rest of
                    the script do not apply.
                </p>

                <fieldset v-if="table && (hasFilter || selectedRows > 0)">
                    <legend class="mb-1 text-[11.5px] font-semibold text-fg-muted">Rows</legend>
                    <div class="flex flex-wrap gap-x-4 gap-y-1">
                        <label class="flex items-center gap-1.5"><input v-model="scope" type="radio" value="all" class="accent-accent" data-scope="all" /> All rows</label>
                        <label v-if="hasFilter" class="flex items-center gap-1.5">
                            <input v-model="scope" type="radio" value="filter" class="accent-accent" data-scope="filter" /> Current filter
                        </label>
                        <label v-if="selectedRows > 0" class="flex items-center gap-1.5" :class="canExportSelected ? '' : 'opacity-50'">
                            <input v-model="scope" type="radio" value="selected" class="accent-accent" data-scope="selected" :disabled="!canExportSelected" />
                            {{ selectedRows.toLocaleString() }} selected row{{ selectedRows === 1 ? '' : 's' }}
                        </label>
                    </div>
                    <p v-if="selectedRows > 0 && !canExportSelected" class="mt-1 text-[11.5px] text-fg-muted">
                        The selected rows cannot be found again: the table has no primary key or unique key on NOT NULL columns, or the key is binary. Use CSV or JSON
                        in the Export menu for them.
                    </p>
                </fieldset>

                <div class="grid grid-cols-2 gap-x-3 gap-y-2">
                    <label class="block">
                        <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">Format</span>
                        <select v-model="format" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="format">
                            <option v-for="entry in FORMATS" :key="entry.value" :value="entry.value" :disabled="unavailable(entry.value) !== null">
                                {{ entry.label }}{{ unavailable(entry.value) ? ` — ${unavailable(entry.value)}` : '' }}
                            </option>
                        </select>
                    </label>

                    <label v-if="asksText" class="block">
                        <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">Encoding</span>
                        <select v-model="options.encoding" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="encoding">
                            <option value="utf-8">UTF-8</option>
                            <option value="utf-8-bom">UTF-8 with BOM (for Excel)</option>
                            <option value="utf-16le">UTF-16LE</option>
                            <option value="windows-1252">Windows-1252</option>
                        </select>
                    </label>

                    <template v-if="format === 'csv'">
                        <label class="block">
                            <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">Delimiter</span>
                            <select v-model="options.delimiter" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="delimiter">
                                <option value=",">Comma (,)</option>
                                <option value=";">Semicolon (;)</option>
                                <option :value="'\t'">Tab</option>
                                <option value="|">Pipe (|)</option>
                            </select>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">Text for NULL</span>
                            <input v-model="options.nullText" type="text" maxlength="50" class="h-7 w-full rounded border border-line bg-surface px-2" placeholder="Empty" data-field="nullText" />
                        </label>
                    </template>

                    <label v-if="format === 'json'" class="block">
                        <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">Layout</span>
                        <select v-model="options.layout" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="layout">
                            <option value="array">One array of objects</option>
                            <option value="lines">One object per line</option>
                        </select>
                    </label>

                    <label v-if="asksContent" class="block">
                        <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">Content</span>
                        <select v-model="options.content" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="content">
                            <option value="structure_and_data">Structure and data</option>
                            <option value="data">Data only</option>
                            <option value="structure">Structure only</option>
                        </select>
                    </label>

                    <label v-if="format === 'sql' && target.kind === 'query'" class="block">
                        <span class="mb-1 block text-[11.5px] font-semibold text-fg-muted">Table name in the INSERTs</span>
                        <input v-model="options.targetTable" type="text" maxlength="128" class="h-7 w-full rounded border border-line bg-surface px-2" data-field="targetTable" />
                    </label>
                </div>

                <div v-if="asksText || format === 'xlsx' || wholeTable" class="space-y-1">
                    <label v-if="!wholeTable" class="flex items-center gap-1.5">
                        <input v-model="options.header" type="checkbox" class="accent-accent" data-field="header" /> Header row with the column names
                    </label>
                    <label v-if="format === 'csv'" class="flex items-start gap-1.5">
                        <input v-model="options.protectFormulas" type="checkbox" class="mt-0.5 accent-accent" data-field="protectFormulas" />
                        <span>
                            Protect from spreadsheet formulas
                            <span class="block text-[11.5px] text-fg-muted">
                                Text that starts with = + - @ gets a leading '. This changes the text: turn it off if the file will be imported again.
                            </span>
                        </span>
                    </label>
                    <label v-if="wholeTable" class="flex items-start gap-1.5">
                        <input v-model="options.dropTables" type="checkbox" class="mt-0.5 accent-accent" data-field="dropTables" />
                        <span>
                            Add DROP TABLE IF EXISTS
                            <span class="block text-[11.5px] text-fg-muted">Running the file then deletes tables with the same names first.</span>
                        </span>
                    </label>
                </div>

                <TableChecklist v-if="target.kind === 'tables'" v-model="tables" :connection-id="target.connectionId" :database="target.database" :schema="target.schema" />

                <div v-if="table">
                    <div class="mb-1 flex items-center gap-2 text-[11.5px]">
                        <span class="font-semibold text-fg-muted">Columns</span>
                        <span v-if="wholeTable" class="text-fg-subtle">All: the file creates the whole table</span>
                        <span v-else-if="columns" class="ml-auto flex gap-2">
                            <button type="button" class="text-accent hover:underline" data-testid="columns-all" @click="excluded = new Set()">All</button>
                            <button type="button" class="text-accent hover:underline" data-testid="columns-none" @click="excluded = new Set(columns)">None</button>
                        </span>
                    </div>
                    <p v-if="columnsError" class="text-fg-muted">All columns will be exported. Their names could not be read: {{ columnsError }}</p>
                    <p v-else-if="!columns" class="flex items-center gap-1.5 text-fg-muted"><LoaderCircle class="size-3.5 animate-spin" /> Reading the columns…</p>
                    <div v-else class="grid max-h-40 grid-cols-2 gap-x-3 overflow-auto rounded border border-line bg-surface px-2 py-1 sm:grid-cols-3" :class="wholeTable ? 'opacity-50' : ''">
                        <label v-for="name in columns" :key="name" class="flex min-w-0 items-center gap-1.5 py-0.5" :title="name">
                            <input
                                type="checkbox"
                                class="accent-accent"
                                :checked="wholeTable || !excluded.has(name)"
                                :disabled="wholeTable"
                                :data-column="name"
                                @change="setColumn(name, ($event.target as HTMLInputElement).checked)"
                            />
                            <span class="truncate">{{ name }}</span>
                        </label>
                    </div>
                </div>

                <p v-if="exports.loaded && exports.worker.status === 'offline'" class="flex gap-2 text-fg-muted">
                    <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-warning" />
                    <span>No export worker is running on the server. The export waits until one is started.</span>
                </p>
                <p v-if="error" class="flex gap-2 rounded bg-danger/10 px-3 py-2 text-danger" role="alert">
                    <TriangleAlert class="mt-0.5 size-3.5 shrink-0" />
                    <span class="min-w-0 break-words">{{ error }}</span>
                </p>
            </div>

            <div class="flex items-center justify-end gap-2 border-t border-line px-4 py-3 text-[12.5px]">
                <span v-if="problem" class="mr-auto text-[11.5px] text-fg-muted">{{ problem }}</span>
                <button type="button" class="h-7 rounded border border-line bg-surface px-3 hover:bg-hover" :disabled="starting" @click="emit('close')">Cancel</button>
                <button
                    type="submit"
                    class="flex h-7 items-center gap-1.5 rounded bg-accent px-3 font-medium text-accent-fg hover:opacity-90 disabled:opacity-50"
                    :disabled="starting || problem !== null"
                    data-testid="start-export"
                >
                    <LoaderCircle v-if="starting" class="size-3.5 animate-spin" /> Start Export
                </button>
            </div>
        </form>
    </div>
</template>
