import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import BackupDialog from '@/components/backup/BackupDialog.vue';
import { profile } from '@/components/backup/fixtures';
import { backupsApi } from '@/services/backups';
import { explorerApi } from '@/services/explorer';
import { useConnectionsStore } from '@/stores/connections';
import { useWorkspaceStore } from '@/stores/workspace';

vi.mock('@/services/backups', () => ({ backupsApi: { list: vi.fn(async () => ({ data: [], worker: { status: 'online', extensions: [] } })), create: vi.fn(), restores: vi.fn(async () => []), schedules: vi.fn(async () => []) } }));
vi.mock('@/services/explorer', () => ({ explorerApi: { objects: vi.fn() } }));

const api = vi.mocked(backupsApi);

async function open() {
    vi.mocked(explorerApi.objects).mockResolvedValue([
        { name: 'customers', schema: null, kind: 'table', comment: null, rowEstimate: 10, engine: null },
        { name: 'orders', schema: null, kind: 'table', comment: null, rowEstimate: 20, engine: null },
    ] as never);
    const wrapper = mount(BackupDialog, { props: { target: { connectionId: 4, database: 'shop', schema: null } }, attachTo: document.body });
    await flushPromises();

    return {
        wrapper,
        startButton: () => wrapper.find('[data-testid="start-backup"]'),
        start: async () => {
            await wrapper.find('form').trigger('submit');
            await flushPromises();
        },
    };
}

describe('BackupDialog', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        document.body.innerHTML = '';
        useConnectionsStore().hydrate([profile(4, 'mariadb', ['database.backup'], 'Local')]);
        api.create.mockResolvedValue({ id: 'b1', status: 'queued' } as never);
    });

    it('sends the whole database with its content, then opens the Backups tab', async () => {
        const { wrapper, start } = await open();

        expect(wrapper.text()).toContain('Local');
        expect(wrapper.text()).toContain('shop');
        await wrapper.find('[data-content="structure"]').setValue(true);
        await start();

        expect(api.create).toHaveBeenCalledWith(4, { database: 'shop', tables: [], content: 'structure' });
        expect(wrapper.emitted('close')).toHaveLength(1);
        expect(useWorkspaceStore().activeTab?.kind).toBe('backups');
    });

    it('a tables scope with none ticked keeps Start disabled', async () => {
        const { wrapper, startButton, start } = await open();

        await wrapper.find('[data-scope="tables"]').setValue(true);
        await flushPromises();
        await wrapper.find('[data-testid="tables-none"]').trigger('click');
        expect(startButton().attributes('disabled')).toBeDefined();

        await wrapper.find('[data-table="orders"]').setValue(true);
        expect(startButton().attributes('disabled')).toBeUndefined();
        await start();

        expect(api.create).toHaveBeenCalledWith(4, { database: 'shop', tables: [{ schema: null, name: 'orders' }], content: 'both' });
    });
});
