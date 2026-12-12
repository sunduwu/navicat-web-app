import { defineStore } from 'pinia';
import { computed, ref, shallowRef, watch } from 'vue';
import { exportsApi } from '@/services/exports';
import { ApiError } from '@/services/http';
import { useMessagesStore } from '@/stores/messages';
import { useWorkspaceStore } from '@/stores/workspace';
import type { DataExport, ExportPayload, ExportTarget, ExportWorker } from '@/types/exports';

const TAB_INTERVAL_MS = 2_000;
const BACKGROUND_INTERVAL_MS = 10_000;

const isPending = (item: DataExport): boolean => item.status === 'queued' || item.status === 'running';

/**
 * The user's background exports. While one is pending the list is read again on a
 * timer: often when the Exports tab is shown, rarely otherwise, and not at all while
 * the page is hidden. Each export that ends is reported once in the Messages panel.
 */
export const useExportsStore = defineStore('exports', () => {
    const messages = useMessagesStore();
    const workspace = useWorkspaceStore();

    const items = ref<DataExport[]>([]);
    const worker = ref<ExportWorker>({ status: 'offline', extensions: [] });
    /** Whether the list was read at least once (until then `worker` means nothing). */
    const loaded = ref(false);
    const error = ref<string | null>(null);
    /** What the export dialog is open for. */
    const dialog = shallowRef<ExportTarget | null>(null);

    const pending = computed(() => items.value.filter(isPending).length);
    const tabActive = computed(() => workspace.activeTab?.kind === 'exports');
    const pageHidden = ref(false);

    let requestId = 0;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let unwatch: (() => void) | null = null;

    function report(item: DataExport): void {
        const rows = `${item.rowsWritten.toLocaleString()} row${item.rowsWritten === 1 ? '' : 's'}`;

        if (item.status === 'completed') {
            const warned = item.warnings.length > 0;
            messages.push(
                warned ? 'warning' : 'success',
                `Export finished${warned ? ' with warnings' : ''}: ${item.fileName} (${rows}).${warned ? ` ${item.warnings.join(' ')}` : ''}`,
            );
        } else if (item.status === 'failed') {
            messages.push('error', `Export failed: ${item.fileName}. ${item.error?.message ?? ''}`.trim());
        } else if (item.status === 'cancelled') {
            messages.push('info', `Export cancelled: ${item.fileName}.`);
        }
    }

    function show(next: DataExport[]): void {
        const waiting = new Set(items.value.filter(isPending).map((item) => item.id));
        items.value = next;
        next.filter((item) => waiting.has(item.id) && !isPending(item)).forEach(report);
    }

    function replace(item: DataExport): void {
        show(items.value.some((known) => known.id === item.id) ? items.value.map((known) => (known.id === item.id ? item : known)) : [item, ...items.value]);
    }

    async function refresh(): Promise<void> {
        const id = ++requestId;

        try {
            const list = await exportsApi.list();

            if (id === requestId) {
                worker.value = list.worker;
                loaded.value = true;
                error.value = null;
                show(list.data);
            }
        } catch (caught) {
            if (id === requestId) {
                error.value = caught instanceof ApiError ? caught.message : 'Could not read the exports.';
            }
        } finally {
            if (id === requestId) {
                schedule();
            }
        }
    }

    function schedule(): void {
        clearTimeout(timer);

        if (unwatch && pending.value > 0 && !pageHidden.value) {
            timer = setTimeout(() => void refresh(), tabActive.value ? TAB_INTERVAL_MS : BACKGROUND_INTERVAL_MS);
        }
    }

    function onVisibilityChange(): void {
        pageHidden.value = document.hidden;
    }

    /** Read the list now and keep it current until stopWatching(). */
    function startWatching(): void {
        stopWatching();
        onVisibilityChange();
        document.addEventListener('visibilitychange', onVisibilityChange);
        unwatch = watch([tabActive, pageHidden], ([active, hidden]) => {
            // Shown again: what is on screen may be old.
            if (!hidden && (active || pending.value > 0)) {
                void refresh();
            } else {
                schedule();
            }
        });
        void refresh();
    }

    function stopWatching(): void {
        clearTimeout(timer);
        document.removeEventListener('visibilitychange', onVisibilityChange);
        unwatch?.();
        unwatch = null;
    }

    function openDialog(target: ExportTarget): void {
        dialog.value = target;
        // The dialog offers only what the worker can write.
        void refresh();
    }

    function closeDialog(): void {
        dialog.value = null;
    }

    /** @throws ApiError when the server refuses the export */
    async function start(connectionId: number, payload: ExportPayload): Promise<DataExport> {
        const item = await exportsApi.create(connectionId, payload);
        replace(item);
        void refresh();

        return item;
    }

    async function attempt(action: () => Promise<void>): Promise<void> {
        try {
            await action();
            // An answer that is still on its way may be older than this change.
            requestId++;
            schedule();
        } catch (caught) {
            messages.push('error', caught instanceof ApiError ? caught.message : 'The request failed.');
            await refresh();
        }
    }

    const cancel = (id: string): Promise<void> => attempt(async () => replace(await exportsApi.cancel(id)));

    const remove = (id: string): Promise<void> =>
        attempt(async () => {
            await exportsApi.remove(id);
            items.value = items.value.filter((item) => item.id !== id);
        });

    return { items, worker, loaded, error, pending, dialog, refresh, startWatching, stopWatching, openDialog, closeDialog, start, cancel, remove };
});
