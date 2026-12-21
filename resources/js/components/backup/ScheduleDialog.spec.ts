import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ScheduleDialog from '@/components/backup/ScheduleDialog.vue';
import { profile, scheduleItem } from '@/components/backup/fixtures';
import { backupsApi } from '@/services/backups';
import { useConnectionsStore } from '@/stores/connections';

vi.mock('@/services/backups', () => ({ backupsApi: { list: vi.fn(), createSchedule: vi.fn(), updateSchedule: vi.fn(), restores: vi.fn(), schedules: vi.fn() } }));
vi.mock('@/services/explorer', () => ({ explorerApi: { objects: vi.fn(async () => []) } }));

const api = vi.mocked(backupsApi);

describe('ScheduleDialog', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        document.body.innerHTML = '';
        useConnectionsStore().hydrate([profile(4, 'mariadb', ['database.backup'], 'Local')]);
        api.createSchedule.mockResolvedValue(scheduleItem());
        api.updateSchedule.mockResolvedValue(scheduleItem());
    });

    it('Save is disabled until one retention rule is set, and sends the schedule', async () => {
        const wrapper = mount(ScheduleDialog, { props: { target: { connectionId: 4, database: 'shop', schema: null, schedule: null } }, attachTo: document.body });
        await flushPromises();
        const field = (name: string) => wrapper.find(`[data-field="${name}"]`);
        const save = () => wrapper.find('[data-testid="save-schedule"]');

        await field('keepLast').setValue('');
        expect(save().attributes('disabled')).toBeDefined();
        await field('keepDays').setValue('14');
        expect(save().attributes('disabled')).toBeUndefined();

        await field('frequency').setValue('weekly');
        await field('weekday').setValue('7');
        await field('time').setValue('03:30');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(api.createSchedule).toHaveBeenCalledWith(4, {
            database: 'shop',
            tables: null,
            content: 'both',
            frequency: 'weekly',
            weekday: 7,
            time: '03:30',
            keep_last: null,
            keep_days: 14,
        });
        expect(wrapper.emitted('close')).toHaveLength(1);
    });

    it('edits an existing schedule', async () => {
        const wrapper = mount(ScheduleDialog, { props: { target: { connectionId: 4, database: 'shop', schema: null, schedule: scheduleItem() } }, attachTo: document.body });
        await flushPromises();

        expect((wrapper.find('[data-field="keepLast"]').element as HTMLInputElement).value).toBe('7');
        await wrapper.find('[data-field="time"]').setValue('04:00');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(api.updateSchedule).toHaveBeenCalledWith(3, expect.objectContaining({ time: '04:00', keep_last: 7, keep_days: null, frequency: 'daily', weekday: null }));
    });
});
