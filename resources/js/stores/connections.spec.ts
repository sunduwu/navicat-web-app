import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { connectionsApi } from '@/services/connections';
import { ApiError } from '@/services/http';
import { useConnectionsStore } from '@/stores/connections';
import { useMessagesStore } from '@/stores/messages';
import type { ConnectionProfile } from '@/types';

vi.mock('@/services/connections', () => ({
    connectionsApi: {
        list: vi.fn(),
        create: vi.fn(),
        update: vi.fn(),
        remove: vi.fn(),
        duplicate: vi.fn(),
        test: vi.fn(),
        testSettings: vi.fn(),
        connect: vi.fn(),
        reconnect: vi.fn(),
        disconnect: vi.fn(),
    },
}));

const api = vi.mocked(connectionsApi);

function profile(overrides: Partial<ConnectionProfile> = {}): ConnectionProfile {
    return {
        id: 1,
        name: 'Local',
        color: null,
        folder: null,
        type: 'mariadb',
        engineLabel: 'MariaDB',
        supportsSchemas: false,
        objectTypes: ['table', 'view', 'procedure', 'function', 'trigger'],
        host: '127.0.0.1',
        port: 3307,
        effectivePort: 3307,
        username: 'root',
        database: null,
        filePath: null,
        sslMode: 'prefer',
        connectTimeout: 10,
        queryTimeout: 30,
        hasPassword: false,
        ssl: { ca: null, cert: null, hasKey: false },
        ssh: { enabled: false, host: null, port: 22, username: null, auth: null, hasPassword: false, hasKey: false, hasPassphrase: false, hostKey: null },
        state: { status: 'disconnected', connectedAt: null, lastActivityAt: null, serverVersion: null, encrypted: false },
        lastError: null,
        serverVersion: null,
        lastConnectedAt: null,
        lastTestedAt: null,
        createdAt: '2026-12-07T00:00:00+00:00',
        updatedAt: '2026-12-07T00:00:00+00:00',
        ...overrides,
    };
}

describe('connections store', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.resetAllMocks();
    });

    it('sorts by folder then name, ungrouped last', () => {
        const store = useConnectionsStore();
        store.hydrate([
            profile({ id: 1, name: 'b' }),
            profile({ id: 2, name: 'a', folder: 'Prod' }),
            profile({ id: 3, name: 'A' }),
        ]);

        expect(store.sorted.map((p) => p.id)).toEqual([2, 3, 1]);
    });

    it('connects and replaces the profile with the server state', async () => {
        const store = useConnectionsStore();
        store.hydrate([profile()]);
        api.connect.mockResolvedValue(profile({ state: { status: 'connected', connectedAt: 'x', lastActivityAt: 'x', serverVersion: '10.4', encrypted: false } }));

        const connected = await store.connect(1);

        expect(connected).toBe(true);
        expect(store.byId(1)?.state.status).toBe('connected');
        expect(store.busy[1]).toBeUndefined();
    });

    it('reports a failed connect and refreshes the saved error', async () => {
        const store = useConnectionsStore();
        const messages = useMessagesStore();
        store.hydrate([profile()]);
        api.connect.mockRejectedValue(new ApiError('Access denied for user.', 'authentication_failed', 422));
        api.list.mockResolvedValue([profile({ lastError: { code: 'authentication_failed', message: 'Access denied for user.' } })]);

        const connected = await store.connect(1);

        expect(connected).toBe(false);
        expect(messages.items.at(-1)?.text).toBe('Local: Access denied for user.');
        expect(store.byId(1)?.lastError?.code).toBe('authentication_failed');
    });

    it('ignores a second action while one is running', async () => {
        const store = useConnectionsStore();
        store.hydrate([profile()]);
        let resolve!: (value: ConnectionProfile) => void;
        api.connect.mockReturnValue(new Promise((r) => (resolve = r)));

        const first = store.connect(1);
        expect(store.busy[1]).toBe('connect');
        await store.disconnect(1);
        expect(api.disconnect).not.toHaveBeenCalled();

        resolve(profile());
        await first;
    });

    it('drops a connection the server no longer knows', async () => {
        const store = useConnectionsStore();
        store.hydrate([profile()]);
        api.disconnect.mockRejectedValue(new ApiError('Not found.', 'not_found', 404));

        await store.disconnect(1);

        expect(store.items).toHaveLength(0);
    });

    it('removes a deleted connection', async () => {
        const store = useConnectionsStore();
        store.hydrate([profile(), profile({ id: 2, name: 'Other' })]);
        api.remove.mockResolvedValue();

        await store.remove(1);

        expect(store.items.map((p) => p.id)).toEqual([2]);
    });
});
