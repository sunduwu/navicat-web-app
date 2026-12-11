import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import TableActionDialog from '@/components/dialogs/TableActionDialog.vue';
import { ApiError } from '@/services/http';
import { schemaApi } from '@/services/schema';
import { useLayoutStore } from '@/stores/layout';
import { useWorkspaceStore } from '@/stores/workspace';
import type { SchemaPlan, TableActionKind } from '@/types/schema';

vi.mock('@/services/schema', () => ({
    schemaApi: { definition: vi.fn(), editorInfo: vi.fn(), preview: vi.fn(), apply: vi.fn(), previewAction: vi.fn(), action: vi.fn() },
}));

const api = vi.mocked(schemaApi);
const location = { connectionId: 7, database: 'shop', schema: 'sales', table: 'orders' };

function plan(statements: string[], destructive = false): SchemaPlan {
    return { statements, warnings: [], atomic: true, rebuild: false, destructive, empty: false, planHash: 'a'.repeat(64) };
}

function mountDialog(action: TableActionKind, engine = 'pgsql') {
    return mount(TableActionDialog, { props: { action, location, engine }, attachTo: document.body });
}

/** Tabs of the table being changed, plus one of another table. */
function openTabs() {
    const workspace = useWorkspaceStore();
    workspace.open('structure', { key: 'a', title: 'orders', params: { ...location, objectKind: 'table' } });
    workspace.open('data', { key: 'b', title: 'orders', params: { ...location, objectKind: 'table' } });
    workspace.open('structure', { key: 'c', title: 'customers', params: { ...location, table: 'customers', objectKind: 'table' } });

    return workspace;
}

describe('TableActionDialog', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        document.body.innerHTML = '';
    });

    it('shows the dry-run SQL', async () => {
        api.previewAction.mockResolvedValue(plan(['TRUNCATE TABLE "sales"."orders"'], true));
        const wrapper = mountDialog('truncate');
        await flushPromises();

        expect(api.previewAction).toHaveBeenCalledWith(7, { database: 'shop', schema: 'sales', table: 'orders', action: 'truncate', cascade: false });
        expect(wrapper.find('[data-testid="action-sql"]').text()).toContain('TRUNCATE TABLE "sales"."orders"');

        await wrapper.find('[data-testid="action-cascade"]').setValue(true);
        await flushPromises();
        expect(api.previewAction).toHaveBeenLastCalledWith(7, expect.objectContaining({ action: 'truncate', cascade: true }));
    });

    it('offers cascade only on PostgreSQL', async () => {
        api.previewAction.mockResolvedValue(plan(['TRUNCATE TABLE `orders`'], true));
        const wrapper = mountDialog('truncate', 'mysql');
        await flushPromises();

        expect(wrapper.find('[data-testid="action-cascade"]').exists()).toBe(false);
    });

    it('drop button disabled until the exact name is typed', async () => {
        api.previewAction.mockResolvedValue(plan(['DROP TABLE "sales"."orders"'], true));
        api.action.mockResolvedValue({ applied: ['DROP TABLE "sales"."orders"'], timeMs: 2 });
        const wrapper = mountDialog('drop');
        await flushPromises();

        const confirm = () => wrapper.find('[data-testid="action-confirm"]');
        expect(confirm().attributes('disabled')).toBeDefined();

        await wrapper.find('[data-testid="action-confirm-name"]').setValue('Orders');
        expect(confirm().attributes('disabled')).toBeDefined();

        await wrapper.find('[data-testid="action-confirm-name"]').setValue('orders');
        expect(confirm().attributes('disabled')).toBeUndefined();

        await confirm().trigger('click');
        await flushPromises();
        expect(api.action).toHaveBeenCalledWith(7, { database: 'shop', schema: 'sales', table: 'orders', action: 'drop', confirmName: 'orders' });
    });

    it('referenced table error is shown and nothing is closed', async () => {
        api.previewAction.mockResolvedValue(plan(['DROP TABLE "sales"."orders"'], true));
        api.action.mockRejectedValue(
            new ApiError('“orders” is referenced by foreign keys of other tables: sales.items.items_order_fk.', 'referenced_table', 422),
        );
        const workspace = openTabs();
        const layout = useLayoutStore();
        const wrapper = mountDialog('drop');
        await flushPromises();

        await wrapper.find('[data-testid="action-confirm-name"]').setValue('orders');
        await wrapper.find('[data-testid="action-confirm"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[role="alert"]').text()).toContain('is referenced by foreign keys of other tables: sales.items.items_order_fk.');
        expect(workspace.tabs.filter((tab) => tab.kind !== 'welcome')).toHaveLength(3);
        expect(layout.explorerReloadRequest).toBeNull();
        expect(wrapper.emitted('close')).toBeUndefined();
    });

    it('rename refreshes the node and closes old tabs', async () => {
        api.previewAction.mockResolvedValue(plan(['ALTER TABLE "sales"."orders" RENAME TO "purchases"']));
        api.action.mockResolvedValue({ applied: ['ALTER TABLE "sales"."orders" RENAME TO "purchases"'], timeMs: 1 });
        const workspace = openTabs();
        const layout = useLayoutStore();
        const wrapper = mountDialog('rename');
        await flushPromises();

        expect(wrapper.find('[data-testid="action-confirm"]').attributes('disabled')).toBeDefined();
        await wrapper.find('[data-testid="action-new-name"]').setValue('purchases');
        await flushPromises();
        expect(api.previewAction).toHaveBeenLastCalledWith(7, expect.objectContaining({ action: 'rename', newName: 'purchases' }));

        await wrapper.find('[data-testid="action-confirm"]').trigger('click');
        await flushPromises();

        expect(api.action).toHaveBeenCalledWith(7, { database: 'shop', schema: 'sales', table: 'orders', action: 'rename', newName: 'purchases' });
        expect(layout.explorerReloadRequest).toMatchObject({ connectionId: 7, database: 'shop', schema: 'sales' });
        const remaining = workspace.tabs.filter((tab) => tab.kind !== 'welcome').map((tab) => tab.params.table);
        expect(remaining).toEqual(['customers']);
        expect(wrapper.emitted('close')).toHaveLength(1);
    });
});
