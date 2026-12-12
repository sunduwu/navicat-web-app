import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ObjectActionDialog from '@/components/objects/ObjectActionDialog.vue';
import { ApiError } from '@/services/http';
import { objectApi } from '@/services/objects';
import { useLayoutStore } from '@/stores/layout';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ObjectAction, ObjectLocation } from '@/types/objects';

vi.mock('@/services/objects', () => ({
    objectApi: { definition: vi.fn(), preview: vi.fn(), apply: vi.fn(), action: vi.fn(), maintenance: vi.fn(), run: vi.fn() },
}));

const api = vi.mocked(objectApi);
const view: ObjectLocation = { connectionId: 7, database: 'shop', schema: 'sales', kind: 'view', name: 'big_orders', table: null, lookupName: 'big_orders' };
const trigger: ObjectLocation = { connectionId: 7, database: 'shop', schema: 'sales', kind: 'trigger', name: 'touch', table: 'orders', lookupName: 'touch' };

function plan(statements: string[], destructive = false) {
    return { statements, warnings: [], atomic: true, destructive };
}

function mountDialog(action: ObjectAction, location = view) {
    return mount(ObjectActionDialog, { props: { action, location }, attachTo: document.body });
}

/** Tabs of the view (editor, data), plus another view's editor. */
function openTabs() {
    const workspace = useWorkspaceStore();
    const params = { connectionId: 7, database: 'shop', schema: 'sales' };
    workspace.open('definition', { key: 'a', title: 'big_orders', params: { ...params, objectType: 'view', name: 'big_orders', lookupName: 'big_orders', table: null, arguments: null } });
    workspace.open('data', { key: 'b', title: 'big_orders', params: { ...params, table: 'big_orders', objectKind: 'view' } });
    workspace.open('definition', { key: 'c', title: 'other', params: { ...params, objectType: 'view', name: 'other', lookupName: 'other', table: null, arguments: null } });

    return workspace;
}

describe('ObjectActionDialog', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        document.body.innerHTML = '';
    });

    it('rename: dry run, then apply closes the old tabs and reloads the explorer', async () => {
        api.action.mockImplementation(async (_loc, _action, options) =>
            options.dryRun
                ? plan([`ALTER VIEW "sales"."big_orders" RENAME TO "${options.newName}"`])
                : { applied: ['ALTER VIEW …'], timeMs: 2, object: { ...view, name: 'large_orders', lookupName: null } },
        );
        const workspace = openTabs();
        const reload = vi.spyOn(useLayoutStore(), 'requestExplorerReload');
        const wrapper = mountDialog('rename');
        await flushPromises();

        expect(wrapper.find('[data-testid="action-confirm"]').attributes('disabled')).toBeDefined();
        await wrapper.find('[data-testid="action-new-name"]').setValue('large_orders');
        await flushPromises();
        expect(api.action).toHaveBeenLastCalledWith(view, 'rename', { newName: 'large_orders', dryRun: true });
        expect(wrapper.find('[data-testid="action-sql"]').text()).toContain('RENAME TO "large_orders"');

        await wrapper.find('[data-testid="action-confirm"]').trigger('click');
        await flushPromises();

        expect(api.action).toHaveBeenLastCalledWith(view, 'rename', { newName: 'large_orders', dryRun: false });
        expect(workspace.tabs.map((tab) => tab.title)).toEqual(['other']);
        expect(reload).toHaveBeenCalledWith(7, 'shop', 'sales', 'view');
        expect(wrapper.emitted('close')).toHaveLength(1);
    });

    it('drop is disabled until the exact name is typed', async () => {
        api.action.mockImplementation(async (_loc, _action, options) =>
            options.dryRun ? plan(['DROP VIEW "sales"."big_orders"'], true) : { applied: ['DROP VIEW "sales"."big_orders"'], timeMs: 1, object: null },
        );
        openTabs();
        const wrapper = mountDialog('drop');
        await flushPromises();

        expect(api.action).toHaveBeenCalledWith(view, 'drop', { dryRun: true });
        expect(wrapper.find('[data-testid="action-sql"]').text()).toContain('DROP VIEW');
        const confirm = () => wrapper.find('[data-testid="action-confirm"]');
        await wrapper.find('[data-testid="action-confirm-name"]').setValue('Big_Orders');
        expect(confirm().attributes('disabled')).toBeDefined();
        await wrapper.find('[data-testid="action-confirm-name"]').setValue('big_orders');
        expect(confirm().attributes('disabled')).toBeUndefined();

        await confirm().trigger('click');
        await flushPromises();
        expect(api.action).toHaveBeenLastCalledWith(view, 'drop', { confirmName: 'big_orders', dryRun: false });
        expect(useWorkspaceStore().tabs.map((tab) => tab.title)).toEqual(['other']);
    });

    it('enable and disable send the action', async () => {
        api.action.mockImplementation(async (_loc, _action, options) =>
            options.dryRun ? plan(['ALTER TABLE "sales"."orders" ENABLE TRIGGER "touch"']) : { applied: ['ALTER TABLE …'], timeMs: 1, object: { ...trigger, name: 'touch' } },
        );
        const reload = vi.spyOn(useLayoutStore(), 'requestExplorerReload');
        const wrapper = mountDialog('enable', trigger);
        await flushPromises();

        expect(wrapper.find('[data-testid="action-sql"]').text()).toContain('ENABLE TRIGGER');
        await wrapper.find('[data-testid="action-confirm"]').trigger('click');
        await flushPromises();

        expect(api.action).toHaveBeenLastCalledWith(trigger, 'enable', { dryRun: false });
        expect(reload).toHaveBeenCalledWith(7, 'shop', 'sales', 'trigger');
    });

    it('a refusal leaves the tabs open and shows the message', async () => {
        api.action.mockImplementation(async (_loc, _action, options) => {
            if (options.dryRun) {
                return plan(['DROP VIEW "sales"."big_orders"'], true);
            }

            throw new ApiError('cannot drop view big_orders because other objects depend on it', 'query_failed', 422);
        });
        const workspace = openTabs();
        const wrapper = mountDialog('drop');
        await flushPromises();

        await wrapper.find('[data-testid="action-confirm-name"]').setValue('big_orders');
        await wrapper.find('[data-testid="action-confirm"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[role="alert"]').text()).toContain('other objects depend on it');
        expect(workspace.tabs).toHaveLength(3);
        expect(wrapper.emitted('close')).toBeUndefined();
    });

    it('dropping a trigger leaves a trigger of the same name on another table open', async () => {
        api.action.mockImplementation(async (_loc, _action, options) =>
            options.dryRun ? plan(['DROP TRIGGER "touch"'], true) : { applied: ['DROP TRIGGER "touch"'], timeMs: 1, object: null },
        );
        const workspace = useWorkspaceStore();
        for (const table of ['orders', 'items']) {
            workspace.open('definition', {
                key: table,
                title: table,
                params: { connectionId: 7, database: 'shop', schema: 'sales', objectType: 'trigger', name: 'touch', lookupName: 'touch', table, arguments: null },
            });
        }
        const wrapper = mountDialog('drop', trigger);
        await flushPromises();
        await wrapper.find('[data-testid="action-confirm-name"]').setValue('touch');
        await wrapper.find('[data-testid="action-confirm"]').trigger('click');
        await flushPromises();

        expect(workspace.tabs.map((tab) => tab.title)).toEqual(['items']);
    });
});
