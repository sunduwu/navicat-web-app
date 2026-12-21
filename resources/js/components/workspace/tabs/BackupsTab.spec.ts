import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { backupItem, profile, scheduleItem } from '@/components/backup/fixtures';
import BackupsTab from '@/components/workspace/tabs/BackupsTab.vue';
import { backupsApi } from '@/services/backups';
import { useBackupsStore } from '@/stores/backups';
import { useConnectionsStore } from '@/stores/connections';
import type { BackupSchedule, DatabaseBackup } from '@/types/backups';
import type { ExportWorker } from '@/types/exports';

vi.mock('@/services/backups', () => ({
    backupsApi: { list: vi.fn(), restores: vi.fn(), schedules: vi.fn(), cancel: vi.fn(), remove: vi.fn(), cancelRestore: vi.fn(), updateSchedule: vi.fn(), removeSchedule: vi.fn() },
}));

const api = vi.mocked(backupsApi);

async function show(items: DatabaseBackup[], schedules: BackupSchedule[] = [], worker: ExportWorker['status'] = 'online') {
    api.list.mockResolvedValue({ data: items, worker: { status: worker, extensions: [] } });
    api.restores.mockResolvedValue([]);
    api.schedules.mockResolvedValue(schedules);
    const wrapper = mount(BackupsTab, { props: { tab: { id: 'backups:backups', kind: 'backups', title: 'Backups', params: {} } }, attachTo: document.body });
    await flushPromises();

    return {
        wrapper,
        text: (id: string) => wrapper.find(`[data-backup="${id}"]`).text().replace(/\s+/g, ' '),
        buttons: (id: string) => wrapper.findAll(`[data-backup="${id}"] [data-action]`).map((button) => button.attributes('data-action')),
        action: (id: string, name: string) => wrapper.find(`[data-backup="${id}"] [data-action="${name}"]`),
        scheduleAction: (id: number, name: string) => wrapper.find(`[data-schedule="${id}"] [data-action="${name}"]`),
    };
}

describe('BackupsTab', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        document.body.innerHTML = '';
        useConnectionsStore().hydrate([profile(4, 'mariadb', ['database.backup', 'database.restore'], 'Local')]);
    });

    it('shows the progress of a running backup, which can only be cancelled', async () => {
        const running = backupItem({ id: 'r', status: 'running', phase: 'dumping', currentObject: 'orders', bytes: 5 * 1024 * 1024, finishedAt: null, canDownload: false, canDelete: false });
        const { text, buttons, action } = await show([running]);

        expect(text('r')).toContain('Writing the backup');
        expect(text('r')).toContain('orders');
        expect(text('r')).toContain('5.0 MB');
        expect(buttons('r')).toEqual(['cancel']);

        api.cancel.mockResolvedValue({ ...running, cancelRequested: true });
        await action('r', 'cancel').trigger('click');
        await flushPromises();
        expect(api.cancel).toHaveBeenCalledWith('r');
    });

    it('offers only the actions the server allows for a finished backup', async () => {
        const { buttons, text, action } = await show([
            backupItem({ id: 'all' }),
            backupItem({ id: 'shared', canDelete: false, canRestore: false, kind: 'scheduled', tables: [{ schema: null, name: 'orders' }] }),
            backupItem({ id: 'failed', status: 'failed', error: 'mysqldump: Access denied', canDownload: false, canRestore: false }),
        ]);

        expect(buttons('all')).toEqual(['restore', 'download', 'delete']);
        expect(buttons('shared')).toEqual(['download']);
        expect(text('shared')).toContain('Scheduled');
        expect(text('shared')).toContain('orders');
        expect(buttons('failed')).toEqual(['delete']);
        expect(text('failed')).toContain('Access denied');
        expect(action('all', 'download').attributes('href')).toBe('/api/backups/all/download');

        await action('all', 'restore').trigger('click');
        expect(useBackupsStore().restoreDialog?.id).toBe('all');
    });

    it('asks before deleting a backup', async () => {
        api.remove.mockResolvedValue();
        const { wrapper, action } = await show([backupItem()]);

        await action('b1', 'delete').trigger('click');
        expect(api.remove).not.toHaveBeenCalled();
        await wrapper.find('[data-testid="confirm-delete-backup"]').trigger('click');
        await flushPromises();
        expect(api.remove).toHaveBeenCalledWith('b1');
    });

    it('lists schedules; deleting one asks whether to delete its backups too', async () => {
        api.removeSchedule.mockResolvedValue();
        api.updateSchedule.mockResolvedValue(scheduleItem({ enabled: false }));
        const { wrapper, scheduleAction } = await show([], [scheduleItem({ lastStatus: 'completed' })]);

        const row = wrapper.find('[data-schedule="3"]').text().replace(/\s+/g, ' ');
        expect(row).toContain('Daily at 02:00');
        expect(row).toContain('Keep the last 7');
        expect(row).toContain('completed');

        await scheduleAction(3, 'pause').trigger('click');
        await flushPromises();
        expect(api.updateSchedule).toHaveBeenCalledWith(3, { enabled: false });

        await scheduleAction(3, 'delete').trigger('click');
        await wrapper.find('[data-testid="delete-schedule-and-backups"]').setValue(true);
        await wrapper.find('[data-testid="confirm-delete-schedule"]').trigger('click');
        await flushPromises();
        expect(api.removeSchedule).toHaveBeenCalledWith(3, true);
    });

    it('says so when no backups exist and no worker runs', async () => {
        const { wrapper } = await show([backupItem({ status: 'queued', finishedAt: null, canDownload: false, canDelete: false, canRestore: false })], [], 'offline');

        expect(wrapper.text()).toContain('No worker');
        api.list.mockResolvedValue({ data: [], worker: { status: 'online', extensions: [] } });
        await useBackupsStore().refresh();
        await flushPromises();
        expect(wrapper.text()).toContain('No backups yet');
    });
});
