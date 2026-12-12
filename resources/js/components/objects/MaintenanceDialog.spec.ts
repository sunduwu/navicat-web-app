import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import MaintenanceDialog from '@/components/objects/MaintenanceDialog.vue';
import { ApiError } from '@/services/http';
import { objectApi } from '@/services/objects';

vi.mock('@/services/objects', () => ({
    objectApi: { definition: vi.fn(), preview: vi.fn(), apply: vi.fn(), action: vi.fn(), maintenance: vi.fn(), run: vi.fn() },
}));

const api = vi.mocked(objectApi);
const table = { connectionId: 3, database: 'main', schema: null, table: 'orders' };

describe('MaintenanceDialog', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        document.body.innerHTML = '';
    });

    it('shows the dry-run SQL and its warnings, then the engine messages', async () => {
        api.maintenance.mockImplementation(async (_id, _table, _action, dryRun) =>
            dryRun
                ? { statements: ['VACUUM "main"'], warnings: [{ code: 'whole_database', message: 'VACUUM rebuilds the whole database file.', destructive: false }], atomic: false, destructive: false }
                : { messages: ['VACUUM "main": done (12 ms)'] },
        );
        const wrapper = mount(MaintenanceDialog, { props: { action: 'vacuum', location: table }, attachTo: document.body });
        await flushPromises();

        expect(api.maintenance).toHaveBeenCalledWith(3, { database: 'main', schema: null, table: 'orders' }, 'vacuum', true);
        expect(wrapper.find('[data-testid="action-sql"]').text()).toContain('VACUUM "main";');
        expect(wrapper.text()).toContain('rebuilds the whole database file');
        expect(wrapper.text()).toContain('may take a long time');

        await wrapper.find('[data-testid="action-confirm"]').trigger('click');
        await flushPromises();

        expect(api.maintenance).toHaveBeenLastCalledWith(3, { database: 'main', schema: null, table: 'orders' }, 'vacuum', false);
        expect(wrapper.find('[data-testid="maintenance-messages"]').text()).toContain('done (12 ms)');
        expect(wrapper.find('[data-testid="action-confirm"]').exists()).toBe(false);
    });

    it('shows a failure', async () => {
        api.maintenance.mockImplementation(async (_id, _table, _action, dryRun) => {
            if (dryRun) {
                return { statements: ['ANALYZE TABLE `orders`'], warnings: [], atomic: true, destructive: false };
            }

            throw new ApiError('Table is locked.', 'query_failed', 422);
        });
        const wrapper = mount(MaintenanceDialog, { props: { action: 'analyze', location: table }, attachTo: document.body });
        await flushPromises();

        await wrapper.find('[data-testid="action-confirm"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[role="alert"]').text()).toContain('Table is locked.');
    });
});
