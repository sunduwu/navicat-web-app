import { defineStore } from 'pinia';
import { ref, shallowRef } from 'vue';
import { usePolledList } from '@/composables/usePolledList';
import { ApiError, toApiError } from '@/services/http';
import { importsApi } from '@/services/imports';
import { useConnectionsStore } from '@/stores/connections';
import { useLayoutStore } from '@/stores/layout';
import { useMessagesStore } from '@/stores/messages';
import type { DataImport, DataImportDetail, ImportFormat, ImportTarget, ReaderOptions, StartImportPayload } from '@/types/imports';
import { closedFeatureHint } from '@/utils/engines';

/** The server takes 40 MB per request here; pieces stay well below. */
export const PIECE_BYTES = 4 * 1024 * 1024;
/** Failed sends of one piece before the upload gives up. */
const TRIES = 3;
const INSPECT_POLL_MS = 1_000;

const isPending = (item: DataImport): boolean => item.status === 'queued' || item.status === 'running';

const plural = (count: number, word: string): string => `${count.toLocaleString()} ${word}${count === 1 ? '' : 's'}`;

/** "2 rows inserted, 1 updated, 3 skipped" — the counts that are not zero. */
export function importCounts(item: DataImport): string {
    if (item.format === 'sql') {
        return `${plural(item.statementsRun, 'statement')} run`;
    }

    const { inserted, updated, kept, bad } = item.rows;
    const parts = [`${plural(inserted, 'row')} inserted`];

    if (updated > 0) {
        parts.push(`${updated.toLocaleString()} updated`);
    }

    if (kept > 0) {
        parts.push(`${kept.toLocaleString()} kept as they were`);
    }

    if (bad > 0) {
        parts.push(`${bad.toLocaleString()} skipped`);
    }

    return parts.join(', ');
}

const aborted = (): ApiError => new ApiError('The upload was stopped.', 'aborted', null);

const sleep = (ms: number): Promise<void> => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * The user's imports, kept current while one is queued or running (usePolledList), and
 * the wizard's steps on the server: upload in pieces, read by the worker, start.
 */
export const useImportsStore = defineStore('imports', () => {
    const messages = useMessagesStore();
    const layout = useLayoutStore();

    /** How many imports completed into each table since the page was opened (data tabs offer a refresh). */
    const changed = ref<Record<string, number>>({});
    const tableKey = (connectionId: number, database: string, schema: string | null, table: string): string => JSON.stringify([connectionId, database, schema, table]);

    function changes(connectionId: number, database: string, schema: string | null, table: string): number {
        return changed.value[tableKey(connectionId, database, schema, table)] ?? 0;
    }

    /** A completed import may have created tables (an SQL file, a new table) and changed rows. */
    function completed(item: DataImport): void {
        if (item.connectionId === null) {
            return;
        }

        layout.requestExplorerReload(item.connectionId, item.target.database, item.target.schema);

        if (item.target.table !== null) {
            const key = tableKey(item.connectionId, item.target.database, item.target.schema, item.target.table);
            changed.value = { ...changed.value, [key]: (changed.value[key] ?? 0) + 1 };
        }
    }

    function report(item: DataImport): void {
        if (item.status === 'completed') {
            completed(item);
            const warned = item.warnings.length > 0;
            messages.push(warned ? 'warning' : 'success', `Import finished${warned ? ' with warnings' : ''}: ${item.name} (${importCounts(item)}).${warned ? ` ${item.warnings.join(' ')}` : ''}`);
        } else if (item.status === 'failed') {
            messages.push('error', `Import failed: ${item.name}. ${item.error?.message ?? ''}`.trim());
        } else if (item.status === 'cancelled') {
            messages.push('info', `Import cancelled: ${item.name}.`);
        }
    }

    const list = usePolledList<DataImport>({ load: importsApi.list, isPending, report, tab: 'imports', readError: 'Could not read the imports.' });
    const { items, replace, refresh, attempt } = list;

    /** What the import wizard is open for. */
    const wizard = shallowRef<ImportTarget | null>(null);

    function openWizard(target: ImportTarget): void {
        const closed = closedFeatureHint(useConnectionsStore().byId(target.connectionId)?.type, 'import');

        if (closed !== null) {
            useMessagesStore().push('warning', closed);

            return;
        }

        wizard.value = target;
        // The wizard says when no worker is there to read the file.
        void refresh();
    }

    function closeWizard(): void {
        wizard.value = null;
    }

    /**
     * Begin an import and send its file. A piece that is lost is sent again from where the
     * server says the file ends; after TRIES failures, a refusal or an abort the import is
     * cancelled, so its file is deleted.
     *
     * @throws ApiError (code 'aborted' when the signal stopped it)
     */
    async function upload(target: ImportTarget, file: File, format: ImportFormat, onProgress: (sent: number, total: number) => void, signal?: AbortSignal): Promise<DataImport> {
        const created = await importsApi.create(target.connectionId, {
            name: file.name,
            size: file.size,
            format,
            target: { database: target.database, schema: target.schema, table: target.kind === 'table' ? (target.table ?? null) : null },
        });
        let current = created;
        let offset = 0;
        let failures = 0;

        try {
            while (offset < file.size) {
                if (signal?.aborted) {
                    throw aborted();
                }

                try {
                    current = await importsApi.append(created.id, offset, file.slice(offset, offset + PIECE_BYTES), signal);
                    offset = current.receivedBytes;
                    failures = 0;
                    onProgress(offset, file.size);
                } catch (caught) {
                    if (signal?.aborted) {
                        throw aborted();
                    }

                    const error = toApiError(caught);

                    if ((error.status !== null && error.code !== 'upload_offset') || ++failures >= TRIES) {
                        throw error;
                    }

                    offset = await importsApi.get(created.id).then(
                        (known) => known.receivedBytes,
                        () => offset,
                    );
                }
            }
        } catch (caught) {
            await importsApi.cancel(created.id).catch(() => undefined);

            throw caught;
        }

        return current;
    }

    /**
     * Have the worker read the file with these options, and wait for what it found.
     *
     * @throws ApiError (code 'aborted' when the signal stopped the wait)
     */
    async function inspect(id: string, options: Partial<ReaderOptions>, signal?: AbortSignal): Promise<DataImportDetail> {
        await importsApi.inspect(id, options);

        for (;;) {
            await sleep(INSPECT_POLL_MS);

            if (signal?.aborted) {
                throw aborted();
            }

            const read = await importsApi.get(id);

            if (read.status !== 'inspecting') {
                return read;
            }
        }
    }

    /** @throws ApiError when the server refuses the choices */
    async function start(id: string, payload: StartImportPayload | Record<string, never>): Promise<DataImport> {
        const item = await importsApi.start(id, payload);
        replace(item);
        void refresh();

        return item;
    }

    /** The wizard was closed before Start: the file is deleted. Failures are not shown. */
    async function discard(id: string): Promise<void> {
        await importsApi.cancel(id).catch(() => undefined);
    }

    const cancel = (id: string): Promise<void> => attempt(async () => replace(await importsApi.cancel(id)));

    const remove = (id: string): Promise<void> =>
        attempt(async () => {
            await importsApi.remove(id);
            items.value = items.value.filter((item) => item.id !== id);
        });

    return {
        items,
        worker: list.worker,
        loaded: list.loaded,
        error: list.error,
        pending: list.pending,
        wizard,
        changes,
        refresh,
        startWatching: list.startWatching,
        stopWatching: list.stopWatching,
        openWizard,
        closeWizard,
        upload,
        inspect,
        start,
        discard,
        cancel,
        remove,
    };
});
