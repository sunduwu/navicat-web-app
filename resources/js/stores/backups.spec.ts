import { flushPromises } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { backupItem } from '@/components/backup/fixtures';
import { backupsApi } from '@/services/backups';
import { useBackupsStore } from '@/stores/backups';
import type { DatabaseRestore } from '@/types/backups';

vi.mock('@/services/backups', () => ({ backupsApi: { list: vi.fn(), restores: vi.fn(), schedules: vi.fn(async () => []) } }));

const api = vi.mocked(backupsApi);

const restore = (status: DatabaseRestore['status']): DatabaseRestore =>
    ({ id: 'r1', status, targetDatabase: 'shop', connectionName: 'Local', warnings: [], error: null, cancelRequested: false }) as unknown as DatabaseRestore;

describe('backups store', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
    });

    it('reads the backups again when a restore ends, to show its safety backup', async () => {
        api.list.mockResolvedValue({ data: [backupItem()], worker: { status: 'online', extensions: [] } });
        api.restores.mockResolvedValue([restore('running')]);
        const store = useBackupsStore();
        await store.refresh();
        expect(store.items).toHaveLength(1);

        api.list.mockResolvedValue({ data: [backupItem({ id: 'safety', kind: 'safety' }), backupItem()], worker: { status: 'online', extensions: [] } });
        api.restores.mockResolvedValue([restore('completed')]);
        const reads = api.list.mock.calls.length;
        await store.refreshRestores();
        await flushPromises();

        expect(api.list.mock.calls.length).toBeGreaterThan(reads);
        expect(store.items.map((item) => item.id)).toEqual(['safety', 'b1']);
    });
});
