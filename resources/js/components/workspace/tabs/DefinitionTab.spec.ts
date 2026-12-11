import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import DefinitionTab from '@/components/workspace/tabs/DefinitionTab.vue';
import { explorerApi } from '@/services/explorer';
import { ApiError } from '@/services/http';
import { useConnectionsStore } from '@/stores/connections';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ConnectionProfile } from '@/types';
import type { WorkspaceTab } from '@/types/workspace';

vi.mock('@/services/explorer', () => ({
    explorerApi: { definition: vi.fn(), structure: vi.fn() },
}));

const api = vi.mocked(explorerApi);

const routineTab: WorkspaceTab = {
    id: 'definition:x',
    kind: 'definition',
    title: 'sales.order_total()',
    params: {
        connectionId: 7,
        database: 'shop',
        schema: 'sales',
        objectType: 'function',
        name: 'order_total',
        lookupName: '16422',
        table: null,
        arguments: 'p_id integer',
    },
};

const triggerTab: WorkspaceTab = {
    id: 'definition:y',
    kind: 'definition',
    title: 'sales.orders_touch',
    params: { connectionId: 7, database: 'shop', schema: 'sales', objectType: 'trigger', name: 'orders_touch', lookupName: 'orders_touch', table: 'orders', arguments: null },
};

function hydrateConnection(status: 'connected' | 'disconnected' = 'connected'): void {
    useConnectionsStore().hydrate([
        {
            id: 7,
            name: 'Prod PG',
            type: 'pgsql',
            supportsSchemas: true,
            objectTypes: ['table', 'view', 'materialized_view', 'procedure', 'function', 'trigger'],
            state: { status, connectedAt: null, lastActivityAt: null, serverVersion: null, encrypted: false },
        } as unknown as ConnectionProfile,
    ]);
}

describe('DefinitionTab', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
    });

    /** Mounts the tab as the active workspace tab (tabs load when first shown). */
    function mountActive(tab: WorkspaceTab) {
        const workspace = useWorkspaceStore();
        workspace.tabs = [...workspace.tabs.filter((existing) => existing.id !== tab.id), tab];
        workspace.activeId = tab.id;

        return mount(DefinitionTab, { props: { tab } });
    }

    it('loads a routine definition by its specific name', async () => {
        hydrateConnection();
        api.definition.mockResolvedValue({ definition: 'CREATE FUNCTION sales.order_total(p_id integer) …' });

        const wrapper = mountActive(routineTab);
        await flushPromises();

        expect(api.definition).toHaveBeenCalledWith(7, { database: 'shop', schema: 'sales', type: 'function', name: '16422', table: null }, false);
        expect(wrapper.find('h1').text()).toBe('sales.order_total(p_id integer)');
        expect(wrapper.find('[data-testid="definition-sql"]').text()).toContain('CREATE FUNCTION sales.order_total');

        await wrapper.findAll('header button').find((button) => button.text().includes('Refresh'))!.trigger('click');
        expect(api.definition).toHaveBeenLastCalledWith(7, expect.objectContaining({ name: '16422' }), true);
    });

    it('says so when the account may not read the body', async () => {
        hydrateConnection();
        api.definition.mockResolvedValue({ definition: null });

        const wrapper = mountActive(routineTab);
        await flushPromises();

        expect(wrapper.find('[data-testid="definition-hidden"]').exists()).toBe(true);
    });

    it('links a trigger to the structure of its table', async () => {
        hydrateConnection();
        api.definition.mockResolvedValue({ definition: 'CREATE TRIGGER orders_touch …' });

        const wrapper = mountActive(triggerTab);
        await flushPromises();

        expect(api.definition).toHaveBeenCalledWith(7, { database: 'shop', schema: 'sales', type: 'trigger', name: 'orders_touch', table: 'orders' }, false);

        await wrapper.find('header p button').trigger('click');
        expect(useWorkspaceStore().activeTab).toMatchObject({ kind: 'structure', params: { schema: 'sales', table: 'orders' } });
    });

    it('offers to connect and reports missing objects', async () => {
        hydrateConnection('disconnected');
        api.definition.mockRejectedValueOnce(new ApiError('Connect to this connection first.', 'not_connected', 409));

        const wrapper = mountActive(routineTab);
        await flushPromises();
        expect(wrapper.find('[role="alert"] button').text()).toContain('Connect to Prod PG');

        api.definition.mockRejectedValueOnce(new ApiError('"16422" does not exist or you cannot see it.', 'object_not_found', 404));
        const missing = mountActive(routineTab);
        await flushPromises();
        expect(missing.find('[role="alert"]').text()).toContain('does not exist');
    });

    it('rejects tabs whose params are no longer valid', async () => {
        const wrapper = mountActive({ ...triggerTab, params: { ...triggerTab.params, table: null } });
        await flushPromises();

        expect(api.definition).not.toHaveBeenCalled();
        expect(wrapper.find('[role="alert"]').text()).toContain('no longer points to a valid object');
    });
});
