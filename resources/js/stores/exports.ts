import { defineStore } from 'pinia';
import { shallowRef } from 'vue';
import { usePolledList } from '@/composables/usePolledList';
import { exportsApi } from '@/services/exports';
import { useConnectionsStore } from '@/stores/connections';
import { useMessagesStore } from '@/stores/messages';
import type { DataExport, ExportPayload, ExportTarget } from '@/types/exports';
import { closedFeatureHint } from '@/utils/engines';

const isPending = (item: DataExport): boolean => item.status === 'queued' || item.status === 'running';

/**
 * The user's background exports, kept current while one is pending (usePolledList).
 * Each export that ends is reported once in the Messages panel.
 */
export const useExportsStore = defineStore('exports', () => {
    const messages = useMessagesStore();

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

    const list = usePolledList<DataExport>({ load: exportsApi.list, isPending, report, tab: 'exports', readError: 'Could not read the exports.' });
    const { items, replace, refresh, attempt } = list;

    /** What the export dialog is open for. */
    const dialog = shallowRef<ExportTarget | null>(null);

    function openDialog(target: ExportTarget): void {
        const closed = closedFeatureHint(useConnectionsStore().byId(target.connectionId)?.type, 'export');

        if (closed !== null) {
            useMessagesStore().push('warning', closed);

            return;
        }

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

    const cancel = (id: string): Promise<void> => attempt(async () => replace(await exportsApi.cancel(id)));

    const remove = (id: string): Promise<void> =>
        attempt(async () => {
            await exportsApi.remove(id);
            items.value = items.value.filter((item) => item.id !== id);
        });

    return {
        items,
        worker: list.worker,
        loaded: list.loaded,
        error: list.error,
        pending: list.pending,
        dialog,
        refresh,
        startWatching: list.startWatching,
        stopWatching: list.stopWatching,
        openDialog,
        closeDialog,
        start,
        cancel,
        remove,
    };
});
