<script setup lang="ts">
import { Ban, CircleCheck, CircleX, Clock, Download, FileDown, FileX2, LoaderCircle, RefreshCw, Trash2, TriangleAlert } from 'lucide-vue-next';
import { onMounted, ref, type Component } from 'vue';
import { useExportsStore } from '@/stores/exports';
import type { DataExport, ExportStatus } from '@/types/exports';
import type { WorkspaceTab } from '@/types/workspace';
import { formatBytes } from '@/utils/resultFormat';
import { routes } from '@/utils/routes';

/** The user's background exports: progress, results and downloads. */
defineProps<{ tab: WorkspaceTab }>();

/** A running export that was silent for this long may have lost its worker (as on the server). */
const SILENT_SECONDS = 120;

const exports = useExportsStore();
const refreshing = ref(false);
/** Exports whose cancel or delete request is on its way. */
const busy = ref(new Set<string>());

const STATUS: Record<ExportStatus, { label: string; icon: Component; class: string }> = {
    queued: { label: 'Waiting', icon: Clock, class: 'text-fg-muted' },
    running: { label: 'Running', icon: LoaderCircle, class: 'text-accent' },
    completed: { label: 'Completed', icon: CircleCheck, class: 'text-success' },
    failed: { label: 'Failed', icon: CircleX, class: 'text-danger' },
    cancelled: { label: 'Cancelled', icon: Ban, class: 'text-fg-muted' },
    expired: { label: 'File deleted', icon: FileX2, class: 'text-fg-muted' },
};

const isPending = (item: DataExport): boolean => item.status === 'queued' || item.status === 'running';

function statusLabel(item: DataExport): string {
    if (isPending(item) && item.cancelRequested) {
        return 'Cancelling…';
    }

    return item.status === 'queued' && exports.loaded && exports.worker.status === 'offline'
        ? 'Waiting: no export worker is running'
        : STATUS[item.status].label;
}

const plural = (count: number, word: string): string => `${count.toLocaleString()} ${word}${count === 1 ? '' : 's'}`;

function progress(item: DataExport): string {
    if (item.status === 'queued') {
        return '';
    }

    const estimate = item.status === 'running' && item.rowsEstimate !== null && item.rowsEstimate >= item.rowsWritten;
    const rows = estimate ? `${item.rowsWritten.toLocaleString()} of ~${plural(item.rowsEstimate!, 'row')}` : plural(item.rowsWritten, 'row');

    if (item.tablesTotal === 1) {
        return rows;
    }

    return `${item.status === 'completed' || item.status === 'expired' ? '' : `${item.tablesDone} of `}${item.tablesTotal} tables, ${rows}`;
}

function time(value: string | null): string {
    return value === null ? '' : new Date(value).toLocaleString();
}

async function refresh(): Promise<void> {
    refreshing.value = true;
    await exports.refresh();
    refreshing.value = false;
}

async function act(item: DataExport, action: (id: string) => Promise<void>): Promise<void> {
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

onMounted(refresh);
</script>

<template>
    <div class="flex h-full min-h-0 flex-col" data-testid="exports-tab">
        <header class="flex shrink-0 items-center gap-2 border-b border-line px-3 py-1.5">
            <FileDown class="size-4 shrink-0 text-fg-muted" />
            <div class="min-w-0">
                <h1 class="text-[13px] font-semibold">Exports</h1>
                <p class="truncate text-[11px] text-fg-muted">Files are written in the background and deleted after a while. You can keep working, or close the page.</p>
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

        <p v-if="exports.error" class="flex shrink-0 gap-2 border-b border-line bg-danger/10 px-3 py-1.5 text-[12px]" role="alert">
            <TriangleAlert class="mt-0.5 size-3.5 shrink-0 text-danger" /> {{ exports.error }}
        </p>

        <p v-if="exports.loaded && exports.worker.status === 'offline' && exports.pending > 0" class="shrink-0 border-b border-line bg-surface-2 px-3 py-1.5 text-[12px] text-fg-muted" role="status">
            Exports are written by a worker process on the server. How to start it: docs/phase-7a-export.md.
        </p>

        <div class="min-h-0 flex-1 overflow-auto">
            <div v-if="exports.items.length === 0" class="flex flex-col items-center gap-2 px-6 py-12 text-center text-[12.5px] text-fg-muted">
                <template v-if="exports.loaded">
                    <FileDown class="size-8 text-fg-subtle" :stroke-width="1.25" />
                    <p>No exports yet. Right-click a table in the explorer and choose “Export…”, or use Export in a data or query tab.</p>
                </template>
                <LoaderCircle v-else-if="!exports.error" class="size-4 animate-spin" />
            </div>

            <table v-else class="w-full border-collapse text-left text-[12.5px]">
                <thead class="sticky top-0 bg-surface-2 text-[11.5px] text-fg-muted">
                    <tr>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">File</th>
                        <th class="border-b border-line min-w-52 px-3 py-1.5 font-semibold">Status</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Progress</th>
                        <th class="border-b border-line px-3 py-1.5 text-right font-semibold">Size</th>
                        <th class="border-b border-line px-3 py-1.5 font-semibold">Started</th>
                        <th class="sticky right-0 border-b border-line bg-surface-2 px-3 py-1.5"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="item in exports.items" :key="item.id" class="group align-top hover:bg-surface-2" :data-export="item.id" :data-status="item.status">
                        <td class="max-w-72 border-b border-line px-3 py-1.5">
                            <p class="truncate font-medium" :title="item.fileName">{{ item.fileName }}</p>
                            <p class="truncate text-[11px] text-fg-muted" :title="item.connectionName">{{ item.connectionName }}</p>
                        </td>
                        <td class="border-b border-line px-3 py-1.5">
                            <span class="flex items-start gap-1.5" :class="STATUS[item.status].class">
                                <component :is="STATUS[item.status].icon" class="mt-0.5 size-3.5 shrink-0" :class="item.status === 'running' ? 'animate-spin' : ''" />
                                {{ statusLabel(item) }}
                            </span>
                            <p v-if="item.error" class="mt-0.5 max-w-lg break-words whitespace-pre-wrap">{{ item.error.message }}</p>
                            <p v-if="item.status === 'running' && (item.silentSeconds ?? 0) >= SILENT_SECONDS" class="mt-0.5 max-w-lg text-warning">
                                No progress for {{ Math.floor((item.silentSeconds ?? 0) / 60) }} min: the worker may have stopped. Cancel to end it.
                            </p>
                            <ul v-if="item.warnings.length > 0" class="mt-0.5 max-w-lg space-y-0.5">
                                <li v-for="(warning, index) in item.warnings" :key="index" class="flex gap-1.5 text-warning">
                                    <TriangleAlert class="mt-0.5 size-3.5 shrink-0" /> <span class="min-w-0 break-words">{{ warning }}</span>
                                </li>
                            </ul>
                        </td>
                        <td class="border-b border-line px-3 py-1.5 whitespace-nowrap tabular-nums">{{ progress(item) }}</td>
                        <td class="border-b border-line px-3 py-1.5 text-right whitespace-nowrap tabular-nums">
                            {{ item.bytesWritten > 0 ? formatBytes(item.bytesWritten) : '' }}
                        </td>
                        <td class="border-b border-line px-3 py-1.5 whitespace-nowrap text-fg-muted" :title="item.status === 'completed' && item.expiresAt ? `The file is kept until ${time(item.expiresAt)}` : undefined">
                            {{ time(item.createdAt) }}
                        </td>
                        <td class="sticky right-0 border-b border-line bg-surface px-3 py-1 group-hover:bg-surface-2">
                            <div class="flex justify-end gap-1 text-[12px]">
                                <a
                                    v-if="item.status === 'completed'"
                                    :href="routes.exportDownload(item.id)"
                                    :download="item.fileName"
                                    class="flex h-6 items-center gap-1 rounded bg-accent px-2 font-medium text-accent-fg hover:opacity-90"
                                    data-action="download"
                                >
                                    <Download class="size-3.5" /> Download
                                </a>
                                <button
                                    v-if="isPending(item)"
                                    type="button"
                                    class="h-6 rounded border border-line px-2 hover:bg-hover disabled:opacity-40"
                                    :disabled="busy.has(item.id) || (item.cancelRequested && (item.silentSeconds ?? 0) < SILENT_SECONDS)"
                                    data-action="cancel"
                                    @click="act(item, exports.cancel)"
                                >
                                    Cancel
                                </button>
                                <button
                                    v-else
                                    type="button"
                                    class="grid size-6 place-items-center rounded border border-line hover:bg-hover disabled:opacity-40"
                                    :disabled="busy.has(item.id)"
                                    title="Delete the file and this entry"
                                    :aria-label="`Delete ${item.fileName}`"
                                    data-action="delete"
                                    @click="act(item, exports.remove)"
                                >
                                    <Trash2 class="size-3.5" />
                                </button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
