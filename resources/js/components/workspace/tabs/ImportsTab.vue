<script setup lang="ts">
import { Ban, CircleCheck, CircleX, Clock, Download, FileUp, ListX, LoaderCircle, RefreshCw, Trash2, TriangleAlert, Upload } from 'lucide-vue-next';
import { onMounted, ref, type Component } from 'vue';
import { ApiError } from '@/services/http';
import { importsApi } from '@/services/imports';
import { importCounts, useImportsStore } from '@/stores/imports';
import type { DataImport, ImportBadRow, ImportStatus } from '@/types/imports';
import type { WorkspaceTab } from '@/types/workspace';
import { formatBytes } from '@/utils/resultFormat';
import { routes } from '@/utils/routes';

/** The user's imports: progress, counts, bad rows and rejected rows. */
defineProps<{ tab: WorkspaceTab }>();

/** A running import that was silent for this long may have lost its worker (as on the server). */
const SILENT_SECONDS = 120;

const imports = useImportsStore();
const refreshing = ref(false);
/** Imports whose cancel or delete request is on its way. */
const busy = ref(new Set<string>());
/** Bad rows of the imports whose list is open (read from the server when opened). */
const badRows = ref<Record<string, ImportBadRow[] | string | null>>({});

const STATUS: Record<ImportStatus, { label: string; icon: Component; class: string }> = {
    uploading: { label: 'Uploading', icon: Upload, class: 'text-fg-muted' },
    inspecting: { label: 'Reading the file', icon: LoaderCircle, class: 'text-fg-muted' },
    ready: { label: 'Not started', icon: Clock, class: 'text-fg-muted' },
    queued: { label: 'Waiting', icon: Clock, class: 'text-fg-muted' },
    running: { label: 'Running', icon: LoaderCircle, class: 'text-accent' },
    completed: { label: 'Completed', icon: CircleCheck, class: 'text-success' },
    failed: { label: 'Failed', icon: CircleX, class: 'text-danger' },
    cancelled: { label: 'Cancelled', icon: Ban, class: 'text-fg-muted' },
};

const isPending = (item: DataImport): boolean => item.status === 'queued' || item.status === 'running';
const isFinished = (item: DataImport): boolean => item.status === 'completed' || item.status === 'failed' || item.status === 'cancelled';

function statusLabel(item: DataImport): string {
    if (!isFinished(item) && item.cancelRequested) {
        return 'Cancelling…';
    }

    return item.status === 'queued' && imports.loaded && imports.worker.status === 'offline' ? 'Waiting: no import worker is running' : STATUS[item.status].label;
}

const place = (item: DataImport): string => [item.target.schema ?? item.target.database, item.target.table].filter(Boolean).join('.');

function progress(item: DataImport): string {
    if (item.status === 'running') {
        // XLSX is unpacked while it is read: its bytes say nothing about the rows left.
        return item.format === 'xlsx' || item.fileBytes === 0
            ? `${item.rows.read.toLocaleString()} row${item.rows.read === 1 ? '' : 's'} read`
            : `${Math.min(100, Math.floor((item.bytesRead / item.fileBytes) * 100))}%`;
    }

    return item.status === 'completed' || item.status === 'failed' || (item.status === 'cancelled' && item.rows.read > 0) ? importCounts(item) : '';
}

/** A failed import of rows is rolled back as a whole. */
const nothingImported = (item: DataImport): boolean => item.status === 'failed' && item.format !== 'sql' && item.rows.inserted + item.rows.updated === 0;

function time(value: string | null): string {
    return value === null ? '' : new Date(value).toLocaleString();
}

async function refresh(): Promise<void> {
    refreshing.value = true;
    await imports.refresh();
    refreshing.value = false;
}

async function act(item: DataImport, action: (id: string) => Promise<void>): Promise<void> {
    if (busy.value.has(item.id)) {
        return;
    }

    busy.value.add(item.id);

    try {
        await action(item.id);
    } finally {
        busy.value.delete(item.id);
    }
}

async function toggleBadRows(item: DataImport): Promise<void> {
    if (item.id in badRows.value) {
        const { [item.id]: _closed, ...open } = badRows.value;
        badRows.value = open;

        return;
    }

    badRows.value = { ...badRows.value, [item.id]: null };

    try {
        const read = await importsApi.get(item.id);
        badRows.value = { ...badRows.value, [item.id]: read.badRows };
    } catch (caught) {
        badRows.value = { ...badRows.value, [item.id]: caught instanceof ApiError ? caught.message : 'The bad rows could not be read.' };
    }
}

onMounted(refresh);
</script>

<template>
    <div class="flex h-full min-h-0 flex-col" data-testid="imports-tab">
        <header class="flex shrink-0 items-center gap-2 border-b border-line px-3 py-1.5">
            <FileUp class="size-4 shrink-0 text-fg-muted" />
            <div class="min-w-0">
                <h1 class="text-[13px] font-semibold">Imports</h1>
                <p class="truncate text-[11px] text-fg-muted">Files are imported in the background. Once an import has started you can keep working, or close the page.</p>
            </div>
            <button
                type="button"
                class="ml-auto flex h-7 shrink-0 items-center gap-1.5 rounded border border-line px-2.5 text-[12px] hover:bg-hover disabled:opacity-40"
                :disabled="refreshing"
                @click="refresh"
            >
                <RefreshCw class="size-3.5" :class="refreshing ? 'animate-spin' : ''" /> Refresh
            </button>
        </header>

        <p v-if="imports.error" class="flex shrink-0 gap-2 border-b border-line bg-danger/10 px-3 py-1.5 text-[12px]" role="alert">
            <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-danger" /> {{ imports.error }}
        </p>

        <p v-if="imports.loaded && imports.worker.status === 'offline' && imports.pending > 0" class="shrink-0 border-b border-line bg-surface-2 px-3 py-1.5 text-[12px] text-fg-muted" role="status">
            Imports are run by a worker process on the server. How to start it: docs/phase-7b-import.md.
        </p>

        <div class="min-h-0 flex-1 overflow-auto">
            <div v-if="imports.items.length === 0" class="flex flex-col items-center gap-2 px-6 py-12 text-center text-[12.5px] text-fg-muted">
                <template v-if="imports.loaded">
                    <FileUp class="size-8 text-fg-subtle" :stroke-width="1.25" />
                    <p>No imports yet. Right-click a table in the explorer and choose “Import…”, or a database or schema for a new table or an SQL file.</p>
                </template>
                <LoaderCircle v-else-if="!imports.error" class="size-4 animate-spin" />
            </div>

            <table v-else class="w-full border-collapse text-left text-[12.5px]">
                <thead class="sticky top-0 bg-surface-2 text-[11.5px] text-fg-muted">
                    <tr>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">File</th>
                        <th class="min-w-52 border-b border-line px-3 py-1.5 font-semibold">Status</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Progress</th>
                        <th class="border-b border-line px-3 py-1.5 text-right font-semibold">Size</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Started</th>
                        <th class="sticky right-0 border-b border-line bg-surface-2 px-3 py-1.5"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="item in imports.items" :key="item.id" class="group align-top hover:bg-surface-2" :data-import="item.id" :data-status="item.status">
                        <td class="max-w-72 border-b border-line px-3 py-1.5">
                            <p class="truncate font-medium" :title="item.name">{{ item.name }}</p>
                            <p class="truncate text-[11px] text-fg-muted" :title="`${item.connectionName} · ${place(item)}`">{{ item.connectionName }} · {{ place(item) }}</p>
                        </td>
                        <td class="border-b border-line px-3 py-1.5">
                            <span class="flex items-start gap-1.5" :class="STATUS[item.status].class">
                                <component :is="STATUS[item.status].icon" class="mt-0.5 size-3.5 shrink-0" :class="item.status === 'running' || item.status === 'inspecting' ? 'animate-spin' : ''" />
                                {{ statusLabel(item) }}
                            </span>
                            <p v-if="nothingImported(item)" class="mt-0.5 font-medium">Nothing was imported.</p>
                            <p v-if="item.error" class="mt-0.5 max-w-lg break-words whitespace-pre-wrap">{{ item.error.message }}</p>
                            <p v-if="item.status === 'running' && (item.silentSeconds ?? 0) >= SILENT_SECONDS" class="mt-0.5 max-w-lg text-warning">
                                No progress for {{ Math.floor((item.silentSeconds ?? 0) / 60) }} min: the worker may have stopped. Cancel to end it.
                            </p>
                            <ul v-if="item.warnings.length > 0" class="mt-0.5 max-w-lg space-y-0.5">
                                <li v-for="(warning, index) in item.warnings" :key="index" class="flex gap-1.5 text-warning">
                                    <TriangleAlert class="mt-0.5 size-3.5 shrink-0" /> <span class="min-w-0 break-words">{{ warning }}</span>
                                </li>
                            </ul>
                            <div v-if="item.id in badRows" class="mt-1 max-w-lg" data-testid="bad-rows">
                                <p v-if="badRows[item.id] === null" class="flex items-center gap-1.5 text-fg-muted"><LoaderCircle class="size-3.5 animate-spin" /> Reading the bad rows…</p>
                                <p v-else-if="typeof badRows[item.id] === 'string'" class="text-danger">{{ badRows[item.id] }}</p>
                                <ul v-else class="max-h-48 space-y-0.5 overflow-auto text-[11.5px]">
                                    <li v-for="bad in badRows[item.id] as ImportBadRow[]" :key="`${bad.position}-${bad.column}`" class="break-words">
                                        <span class="font-medium">{{ item.positionName }} {{ bad.position }}</span><template v-if="bad.column">, {{ bad.column }}</template>: {{ bad.reason }}
                                    </li>
                                    <li v-if="(badRows[item.id] as ImportBadRow[]).length < item.rows.bad" class="text-fg-muted">
                                        The first {{ (badRows[item.id] as ImportBadRow[]).length.toLocaleString() }} of {{ item.rows.bad.toLocaleString() }} are listed.
                                    </li>
                                </ul>
                            </div>
                        </td>
                        <td class="border-b border-line px-3 py-1.5 whitespace-nowrap tabular-nums">{{ progress(item) }}</td>
                        <td class="border-b border-line px-3 py-1.5 text-right whitespace-nowrap tabular-nums">{{ formatBytes(item.fileBytes) }}</td>
                        <td class="border-b border-line px-3 py-1.5 whitespace-nowrap text-fg-muted">{{ time(item.createdAt) }}</td>
                        <td class="sticky right-0 border-b border-line bg-surface px-3 py-1 group-hover:bg-surface-2">
                            <div class="flex justify-end gap-1 text-[12px]">
                                <button
                                    v-if="isFinished(item) && item.rows.bad > 0"
                                    type="button"
                                    class="flex h-6 items-center gap-1 rounded border border-line px-2 hover:bg-hover"
                                    :aria-expanded="item.id in badRows"
                                    data-action="bad-rows"
                                    @click="toggleBadRows(item)"
                                >
                                    <ListX class="size-3.5" /> Bad Rows
                                </button>
                                <a
                                    v-if="item.hasRejectedRows"
                                    :href="routes.importRejected(item.id)"
                                    class="flex h-6 items-center gap-1 rounded border border-line px-2 hover:bg-hover"
                                    title="The rows that were not imported, as CSV, with the reason in import_error"
                                    data-action="rejected"
                                >
                                    <Download class="size-3.5" /> Rejected Rows
                                </a>
                                <button
                                    v-if="isPending(item)"
                                    type="button"
                                    class="h-6 rounded border border-line px-2 hover:bg-hover disabled:opacity-40"
                                    :disabled="busy.has(item.id) || (item.cancelRequested && (item.silentSeconds ?? 0) < SILENT_SECONDS)"
                                    data-action="cancel"
                                    @click="act(item, imports.cancel)"
                                >
                                    Cancel
                                </button>
                                <button
                                    v-else-if="isFinished(item)"
                                    type="button"
                                    class="grid size-6 place-items-center rounded border border-line hover:bg-hover disabled:opacity-40"
                                    :disabled="busy.has(item.id)"
                                    title="Delete this entry and its rejected rows"
                                    :aria-label="`Delete ${item.name}`"
                                    data-action="delete"
                                    @click="act(item, imports.remove)"
                                >
                                    <Trash2 class="size-3.5" />
                                </button>
                                <button
                                    v-else
                                    type="button"
                                    class="h-6 rounded border border-line px-2 hover:bg-hover disabled:opacity-40"
                                    :disabled="busy.has(item.id)"
                                    data-action="cancel"
                                    @click="act(item, imports.cancel)"
                                >
                                    Cancel
                                </button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
