import { flushPromises } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/services/http';
import { importsApi } from '@/services/imports';
import { PIECE_BYTES, useImportsStore } from '@/stores/imports';
import { useLayoutStore } from '@/stores/layout';
import { useConnectionsStore } from '@/stores/connections';
import { useMessagesStore } from '@/stores/messages';
import type { ConnectionProfile } from '@/types';
import type { DataImport, DataImportDetail, ImportTarget } from '@/types/imports';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { engines: [{ type: 'oracle', label: 'Oracle Database', closedFeatures: ['designer', 'objectEditor', 'export', 'import'] }] } }),
}));

vi.mock('@/services/imports', () => ({
    importsApi: { list: vi.fn(), create: vi.fn(), append: vi.fn(), get: vi.fn(), inspect: vi.fn(), start: vi.fn(), cancel: vi.fn(), remove: vi.fn() },
}));

const api = vi.mocked(importsApi);

function item(overrides: Partial<DataImport> = {}): DataImport {
    return {
        id: 'i1',
        name: 'people.csv',
        connectionId: 7,
        connectionName: 'Local',
        format: 'csv',
        positionName: 'line',
        status: 'running',
        target: { database: 'shop', schema: null, table: 'people' },
        fileBytes: 100,
        receivedBytes: 100,
        bytesRead: 10,
        rows: { read: 1, inserted: 0, updated: 0, kept: 0, bad: 0 },
        statementsRun: 0,
        warnings: [],
        error: null,
        hasRejectedRows: false,
        cancelRequested: false,
        silentSeconds: 0,
        createdAt: '2026-12-18T01:00:00+00:00',
        finishedAt: null,
        expiresAt: null,
        ...overrides,
    };
}

const detail = (overrides: Partial<DataImportDetail> = {}): DataImportDetail => ({ ...item({ status: 'ready' }), inspection: null, badRows: [], ...overrides });

const target: ImportTarget = { kind: 'table', connectionId: 7, database: 'shop', schema: null, table: 'people' };

function file(bytes: number): File {
    return new File([new Uint8Array(bytes)], 'people.csv');
}

describe('imports store', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        vi.useFakeTimers();
        api.list.mockResolvedValue({ data: [], worker: { status: 'online', extensions: ['zip'] } });
        api.cancel.mockResolvedValue(item({ status: 'cancelled' }));
    });

    afterEach(() => {
        useImportsStore().stopWatching();
        vi.useRealTimers();
    });

    it('uploads the file in 4 MB pieces, in order', async () => {
        const size = PIECE_BYTES * 2 + 10;
        api.create.mockResolvedValue(item({ status: 'uploading', fileBytes: size, receivedBytes: 0 }));
        api.append.mockImplementation(async (_id, offset, piece) => item({ status: 'uploading', fileBytes: size, receivedBytes: offset + piece.size }));
        const progress = vi.fn();

        const uploaded = await useImportsStore().upload(target, file(size), 'csv', progress);

        expect(api.create).toHaveBeenCalledWith(7, { name: 'people.csv', size, format: 'csv', target: { database: 'shop', schema: null, table: 'people' } });
        expect(api.append.mock.calls.map(([, offset, piece]) => [offset, piece.size])).toEqual([
            [0, PIECE_BYTES],
            [PIECE_BYTES, PIECE_BYTES],
            [PIECE_BYTES * 2, 10],
        ]);
        expect(progress).toHaveBeenLastCalledWith(size, size);
        expect(uploaded.receivedBytes).toBe(size);
    });

    it('resumes from the server offset after a network error, and gives up after 3 tries', async () => {
        const size = PIECE_BYTES + 5;
        api.create.mockResolvedValue(item({ status: 'uploading', fileBytes: size, receivedBytes: 0 }));
        api.append
            .mockRejectedValueOnce(new ApiError('The server could not be reached.', 'network_error', null))
            .mockImplementation(async (_id, offset, piece) => item({ status: 'uploading', fileBytes: size, receivedBytes: offset + piece.size }));
        // The first piece arrived after all.
        api.get.mockResolvedValue(detail({ status: 'uploading', receivedBytes: PIECE_BYTES }));

        await useImportsStore().upload(target, file(size), 'csv', vi.fn());

        expect(api.append.mock.calls.map(([, offset]) => offset)).toEqual([0, PIECE_BYTES]);

        api.append.mockReset().mockRejectedValue(new ApiError('The server could not be reached.', 'network_error', null));
        api.get.mockResolvedValue(detail({ status: 'uploading', receivedBytes: 0 }));

        await expect(useImportsStore().upload(target, file(size), 'csv', vi.fn())).rejects.toThrow('could not be reached');
        expect(api.append).toHaveBeenCalledTimes(3);
        expect(api.cancel).toHaveBeenCalledWith('i1');
    });

    it('does not retry a refusal', async () => {
        api.create.mockResolvedValue(item({ status: 'uploading', receivedBytes: 0 }));
        api.append.mockRejectedValue(new ApiError('No room.', 'disk_full', 507));

        await expect(useImportsStore().upload(target, file(10), 'csv', vi.fn())).rejects.toThrow('No room.');
        expect(api.append).toHaveBeenCalledTimes(1);
    });

    it('stops when aborted, and cancels the import', async () => {
        const controller = new AbortController();
        api.create.mockResolvedValue(item({ status: 'uploading', receivedBytes: 0 }));
        api.append.mockImplementation(async () => {
            controller.abort();
            throw new ApiError('The server could not be reached.', 'network_error', null);
        });

        await expect(useImportsStore().upload(target, file(PIECE_BYTES * 3), 'csv', vi.fn(), controller.signal)).rejects.toMatchObject({ code: 'aborted' });
        expect(api.append).toHaveBeenCalledTimes(1);
        expect(api.cancel).toHaveBeenCalledWith('i1');
    });

    it('a new table and an SQL file have no table', async () => {
        api.create.mockResolvedValue(item({ status: 'uploading', receivedBytes: 0, fileBytes: 1 }));
        api.append.mockResolvedValue(item({ status: 'uploading', receivedBytes: 1, fileBytes: 1 }));

        await useImportsStore().upload({ ...target, kind: 'sql', schema: 'public' }, file(1), 'sql', vi.fn());

        expect(api.create.mock.calls[0]?.[1].target).toEqual({ database: 'shop', schema: 'public', table: null });
    });

    it('waits for the worker to read the file', async () => {
        api.inspect.mockResolvedValue(item({ status: 'inspecting' }));
        api.get.mockResolvedValueOnce(detail({ status: 'inspecting' })).mockResolvedValueOnce(detail({ status: 'ready', inspection: { fields: [], rows: [], sheets: [], table: null, badRows: [], error: null } }));

        const reading = useImportsStore().inspect('i1', { delimiter: ';' });
        await vi.advanceTimersByTimeAsync(2_500);
        const read = await reading;

        expect(api.inspect).toHaveBeenCalledWith('i1', { delimiter: ';' });
        expect(api.get).toHaveBeenCalledTimes(2);
        expect(read.status).toBe('ready');
    });

    it('reports an import that ends, once', async () => {
        const store = useImportsStore();
        api.list.mockResolvedValue({ data: [item()], worker: { status: 'online', extensions: [] } });
        store.startWatching();
        await flushPromises();
        api.list.mockResolvedValue({ data: [item({ status: 'completed', rows: { read: 3, inserted: 2, updated: 1, kept: 0, bad: 0 } })], worker: { status: 'online', extensions: [] } });

        await vi.advanceTimersByTimeAsync(10_000);
        await vi.advanceTimersByTimeAsync(10_000);

        expect(useMessagesStore().items.map((entry) => entry.text)).toEqual(['Import finished: people.csv (2 rows inserted, 1 updated).']);
    });

    it('when an import ends, reloads the tables in the explorer and marks its table as changed', async () => {
        const store = useImportsStore();
        api.list.mockResolvedValue({ data: [item(), item({ id: 'i2', status: 'queued' })], worker: { status: 'online', extensions: [] } });
        store.startWatching();
        await flushPromises();
        expect(store.changes(7, 'shop', null, 'people')).toBe(0);

        api.list.mockResolvedValue({
            data: [item({ status: 'completed' }), item({ id: 'i2', status: 'failed', target: { database: 'shop', schema: null, table: 'other' } })],
            worker: { status: 'online', extensions: [] },
        });
        await vi.advanceTimersByTimeAsync(10_000);

        expect(useLayoutStore().explorerReloadRequest).toMatchObject({ connectionId: 7, database: 'shop', schema: null, group: 'table' });
        expect(store.changes(7, 'shop', null, 'people')).toBe(1);
        expect(store.changes(7, 'shop', null, 'other')).toBe(0);
    });

    it('starts an import and lists it', async () => {
        api.start.mockResolvedValue(item({ status: 'queued' }));
        api.list.mockResolvedValue({ data: [item({ status: 'queued' })], worker: { status: 'online', extensions: [] } });
        const store = useImportsStore();

        await store.start('i1', {});

        expect(api.start).toHaveBeenCalledWith('i1', {});
        expect(store.items[0]?.status).toBe('queued');
    });

    it('does not open on an engine that does not have the feature yet', () => {
        useConnectionsStore().hydrate([{ id: 9, name: 'Ora', type: 'oracle', state: { status: 'connected' } } as unknown as ConnectionProfile]);
        const store = useImportsStore();

        store.openWizard({ kind: 'table', connectionId: 9, database: 'ORCLPDB1', schema: 'HR', table: 'EMP' } as never);

        expect(store.wizard).toBeNull();
        expect(useMessagesStore().items.at(-1)?.text).toBe('Import is not available for Oracle Database yet.');
    });
});
