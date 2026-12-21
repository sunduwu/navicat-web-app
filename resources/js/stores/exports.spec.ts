import { flushPromises } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { exportsApi } from '@/services/exports';
import { ApiError } from '@/services/http';
import { useExportsStore } from '@/stores/exports';
import { useConnectionsStore } from '@/stores/connections';
import { useMessagesStore } from '@/stores/messages';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ConnectionProfile } from '@/types';
import type { DataExport, ExportList, ExportPayload } from '@/types/exports';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { engines: [{ type: 'oracle', label: 'Oracle Database', closedFeatures: ['designer', 'objectEditor', 'export', 'import'] }] } }),
}));

vi.mock('@/services/exports', () => ({
    exportsApi: { list: vi.fn(), create: vi.fn(), cancel: vi.fn(), remove: vi.fn() },
}));

const api = vi.mocked(exportsApi);

function item(overrides: Partial<DataExport> = {}): DataExport {
    return {
        id: 'a',
        name: 'orders',
        fileName: 'orders.csv',
        connectionId: 7,
        connectionName: 'Local',
        format: 'csv',
        status: 'running',
        tablesTotal: 1,
        tablesDone: 0,
        rowsWritten: 10,
        rowsEstimate: 100,
        bytesWritten: 1000,
        warnings: [],
        error: null,
        cancelRequested: false,
        silentSeconds: 0,
        createdAt: '2026-12-13T01:00:00+00:00',
        finishedAt: null,
        expiresAt: null,
        ...overrides,
    };
}

function list(...data: DataExport[]): ExportList {
    return { data, worker: { status: 'online', extensions: ['zip'] } };
}

const payload: ExportPayload = { database: 'shop', format: 'csv', source: { kind: 'table', table: 'orders' }, options: {} };

function setHidden(hidden: boolean): void {
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => hidden });
    document.dispatchEvent(new Event('visibilitychange'));
}

describe('exports store', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        vi.useFakeTimers();
        localStorage.clear();
        api.list.mockResolvedValue(list());
    });

    afterEach(() => {
        useExportsStore().stopWatching();
        Reflect.deleteProperty(document, 'hidden');
        vi.useRealTimers();
    });

    async function watching(...data: DataExport[]) {
        api.list.mockResolvedValue(list(...data));
        const store = useExportsStore();
        store.startWatching();
        await flushPromises();
        api.list.mockClear();

        return store;
    }

    it('asks every 10 seconds while an export is pending elsewhere, every 2 on the Exports tab', async () => {
        await watching(item());

        await vi.advanceTimersByTimeAsync(9_900);
        expect(api.list).not.toHaveBeenCalled();
        await vi.advanceTimersByTimeAsync(200);
        expect(api.list).toHaveBeenCalledTimes(1);

        useWorkspaceStore().open('exports');
        await flushPromises();
        expect(api.list).toHaveBeenCalledTimes(2);
        await vi.advanceTimersByTimeAsync(4_100);
        expect(api.list).toHaveBeenCalledTimes(4);
    });

    it('does not ask when nothing is pending', async () => {
        await watching(item({ status: 'completed' }));

        await vi.advanceTimersByTimeAsync(60_000);

        expect(api.list).not.toHaveBeenCalled();
    });

    it('waits while the page is hidden and asks at once when it is shown again', async () => {
        await watching(item());

        setHidden(true);
        await vi.advanceTimersByTimeAsync(60_000);
        expect(api.list).not.toHaveBeenCalled();

        setHidden(false);
        await flushPromises();
        expect(api.list).toHaveBeenCalledTimes(1);
    });

    it('keeps asking after a request fails', async () => {
        const store = await watching(item());
        api.list.mockRejectedValueOnce(new ApiError('The server could not be reached.', 'network_error', null));

        await vi.advanceTimersByTimeAsync(10_100);
        expect(store.error).toBe('The server could not be reached.');

        await vi.advanceTimersByTimeAsync(10_000);
        expect(api.list).toHaveBeenCalledTimes(2);
        expect(store.error).toBeNull();
    });

    it('says once when an export ends, and nothing for those that had ended before', async () => {
        const messages = useMessagesStore();
        await watching(item(), item({ id: 'b', status: 'completed' }), item({ id: 'c', fileName: 'big.xlsx' }));
        expect(messages.items).toHaveLength(0);

        api.list.mockResolvedValue(
            list(
                item({ status: 'completed', rowsWritten: 1234 }),
                item({ id: 'b', status: 'completed' }),
                item({ id: 'c', fileName: 'big.xlsx', status: 'failed', error: { code: 'x', message: 'Row 812: too long for Excel.' } }),
            ),
        );
        await vi.advanceTimersByTimeAsync(10_100);
        await vi.advanceTimersByTimeAsync(60_000);

        expect(messages.items.map((message) => [message.level, message.text])).toEqual([
            ['success', 'Export finished: orders.csv (1,234 rows).'],
            ['error', 'Export failed: big.xlsx. Row 812: too long for Excel.'],
        ]);
    });

    it('reports the warnings of an export that finished', async () => {
        await watching(item());
        api.list.mockResolvedValue(list(item({ status: 'completed', rowsWritten: 1, warnings: ['3 characters became "?".'] })));

        await vi.advanceTimersByTimeAsync(10_100);

        expect(useMessagesStore().items[0]).toMatchObject({ level: 'warning', text: 'Export finished with warnings: orders.csv (1 row). 3 characters became "?".' });
    });

    it('starts an export, follows it and says when it ends', async () => {
        const store = await watching();
        api.create.mockResolvedValue(item({ status: 'queued' }));
        api.list.mockResolvedValue(list(item({ status: 'queued' })));

        await store.start(7, payload);
        expect(api.create).toHaveBeenCalledWith(7, payload);
        expect(store.pending).toBe(1);

        api.list.mockResolvedValue(list(item({ status: 'completed' })));
        await vi.advanceTimersByTimeAsync(10_100);
        expect(store.pending).toBe(0);
        expect(useMessagesStore().items).toHaveLength(1);
    });

    it('ignores an older answer that arrives late', async () => {
        const store = await watching();
        let answerLate: (value: ExportList) => void = () => undefined;
        api.list.mockReturnValueOnce(new Promise((resolve) => (answerLate = resolve)));
        const late = store.refresh();
        api.list.mockResolvedValueOnce(list(item({ status: 'completed' })));
        await store.refresh();

        answerLate(list());
        await late;

        expect(store.items).toHaveLength(1);
    });

    it('cancels and deletes', async () => {
        const store = await watching(item(), item({ id: 'b', status: 'failed' }));
        api.cancel.mockResolvedValue(item({ cancelRequested: true }));
        api.remove.mockResolvedValue(undefined);

        await store.cancel('a');
        expect(api.cancel).toHaveBeenCalledWith('a');
        expect(store.items[0]!.cancelRequested).toBe(true);

        await store.remove('b');
        expect(store.items.map((entry) => entry.id)).toEqual(['a']);
    });

    it('shows why cancelling failed and reads the real state', async () => {
        const store = await watching(item());
        api.cancel.mockRejectedValue(new ApiError('This export has already ended.', 'already_finished', 409));

        await store.cancel('a');

        expect(useMessagesStore().items[0]).toMatchObject({ level: 'error', text: 'This export has already ended.' });
        expect(api.list).toHaveBeenCalledTimes(1);
    });

    it('does not open on an engine that does not have the feature yet', () => {
        useConnectionsStore().hydrate([{ id: 9, name: 'Ora', type: 'oracle', state: { status: 'connected' } } as unknown as ConnectionProfile]);
        const store = useExportsStore();

        store.openDialog({ kind: 'tables', connectionId: 9, database: 'ORCLPDB1', schema: 'HR' } as never);

        expect(store.dialog).toBeNull();
        expect(useMessagesStore().items.at(-1)?.text).toBe('Export is not available for Oracle Database yet.');
    });
});
