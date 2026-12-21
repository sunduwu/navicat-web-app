import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import RestoreDialog from '@/components/backup/RestoreDialog.vue';
import { backupItem, profile } from '@/components/backup/fixtures';
import { backupsApi } from '@/services/backups';
import { useConnectionsStore } from '@/stores/connections';
import type { DatabaseBackup } from '@/types/backups';

vi.mock('@/services/backups', () => ({ backupsApi: { list: vi.fn(async () => ({ data: [], worker: { status: 'online', extensions: [] } })), restore: vi.fn(), restores: vi.fn(async () => []), schedules: vi.fn(async () => []) } }));

const api = vi.mocked(backupsApi);

async function open(backup: DatabaseBackup = backupItem()) {
    const wrapper = mount(RestoreDialog, { props: { backup }, attachTo: document.body });
    await flushPromises();
    const field = (name: string) => wrapper.find(`[data-field="${name}"]`);

    return {
        wrapper,
        field,
        mode: (name: string) => wrapper.find(`[data-mode="${name}"]`),
        restoreButton: () => wrapper.find('[data-testid="start-restore"]'),
        submit: async () => {
            await wrapper.find('form').trigger('submit');
            await flushPromises();
        },
    };
}

describe('RestoreDialog', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        document.body.innerHTML = '';
        vi.useFakeTimers({ now: new Date(2026, 11, 22, 9, 5), toFake: ['Date'] });
        useConnectionsStore().hydrate([
            profile(4, 'mariadb', ['database.backup', 'database.restore'], 'Local'),
            profile(5, 'mysql', ['database.restore'], 'Staging'),
            profile(6, 'pgsql', ['database.restore'], 'Postgres'),
            profile(7, 'mariadb', ['database.backup'], 'No restore'),
        ]);
        api.restore.mockResolvedValue({ id: 'r1', status: 'queued' } as never);
    });

    it('offers connections of the same family the user may restore into, with a new name by default', async () => {
        const { wrapper, field } = await open();

        const options = wrapper.findAll('[data-field="connection"] option').map((option) => option.text());
        expect(options).toEqual(['Local', 'Staging']);
        expect((field('database').element as HTMLInputElement).value).toBe('shop_restored_20261222_0905');
    });

    it('Original is disabled for another connection and for a structure-only backup', async () => {
        const other = await open();
        await other.field('connection').setValue('5');
        expect(other.mode('original').attributes('disabled')).toBeDefined();
        expect(other.wrapper.text()).toContain('Only into the connection the backup was made from');
        other.wrapper.unmount();

        const structure = await open(backupItem({ content: 'structure' }));
        expect(structure.mode('original').attributes('disabled')).toBeDefined();
        expect(structure.wrapper.text()).toContain('structure-only backup');
    });

    it('the typed name must match exactly in Original mode', async () => {
        const { wrapper, field, mode, restoreButton, submit } = await open();

        await mode('original').setValue(true);
        expect(wrapper.text()).toContain('Objects created after the backup are left');
        expect(restoreButton().attributes('disabled')).toBeDefined();
        await field('confirmation').setValue('SHOP');
        expect(restoreButton().attributes('disabled')).toBeDefined();
        await field('confirmation').setValue('shop');
        expect(restoreButton().attributes('disabled')).toBeUndefined();
        await submit();

        expect(api.restore).toHaveBeenCalledWith('b1', { connection: 4, mode: 'original', database: 'shop', confirmation: 'shop', keep_owners: true });
        expect(wrapper.emitted('close')).toHaveLength(1);
    });

    it('keep owners defaults to on for the same connection and off for another, and warns about flavours', async () => {
        const { wrapper, field, submit } = await open();
        expect((field('keepOwners').element as HTMLInputElement).checked).toBe(true);

        await field('connection').setValue('5');
        expect((field('keepOwners').element as HTMLInputElement).checked).toBe(false);
        expect(wrapper.text()).toContain('MariaDB');
        await submit();

        expect(api.restore).toHaveBeenCalledWith('b1', { connection: 5, mode: 'new', database: 'shop_restored_20261222_0905', keep_owners: false });
    });

    it('a data-only backup into the original database says its tables are emptied', async () => {
        const { wrapper, mode } = await open(backupItem({ content: 'data' }));

        await mode('original').setValue(true);
        expect(wrapper.text()).toContain('emptied');
    });

    it('a data-only backup goes only into its original database, never a new one', async () => {
        const same = await open(backupItem({ content: 'data' }));
        expect(same.mode('new').attributes('disabled')).toBeDefined();
        expect((same.mode('original').element as HTMLInputElement).checked).toBe(true);
        expect(same.wrapper.text()).toContain('A data-only backup goes back into its original database');
        same.wrapper.unmount();

        const other = await open(backupItem({ content: 'data' }));
        await other.field('connection').setValue('5');
        expect(other.mode('original').attributes('disabled')).toBeDefined();
        expect(other.restoreButton().attributes('disabled')).toBeDefined();
        await other.submit();
        expect(api.restore).not.toHaveBeenCalled();
    });
});
