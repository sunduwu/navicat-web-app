import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import StructureTab from '@/components/workspace/tabs/StructureTab.vue';
import { explorerApi } from '@/services/explorer';
import { ApiError } from '@/services/http';
import { useConnectionsStore } from '@/stores/connections';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ConnectionProfile } from '@/types';
import type { WorkspaceTab } from '@/types/workspace';

vi.mock('@/services/explorer', () => ({
    explorerApi: { structure: vi.fn(), databases: vi.fn(), schemas: vi.fn(), objects: vi.fn(), refresh: vi.fn() },
}));

const api = vi.mocked(explorerApi);

const tab: WorkspaceTab = {
    id: 'structure:x',
    kind: 'structure',
    title: 'sales.orders',
    params: { connectionId: 7, database: 'shop', schema: 'sales', table: 'orders', objectKind: 'table' },
};

function hydrateConnection(status: 'connected' | 'disconnected'): void {
    useConnectionsStore().hydrate([
        {
            id: 7,
            name: 'Prod PG',
            type: 'pgsql',
            supportsSchemas: true,
            state: { status, connectedAt: null, lastActivityAt: null, serverVersion: null, encrypted: false },
        } as unknown as ConnectionProfile,
    ]);
}

describe('StructureTab', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
    });

    /** Mounts the tab as the active workspace tab (tabs load when first shown). */
    function mountActive(tab: WorkspaceTab) {
        const workspace = useWorkspaceStore();
        workspace.tabs = [...workspace.tabs.filter((existing) => existing.id !== tab.id), tab];
        workspace.activeId = tab.id;

        return mount(StructureTab, { props: { tab } });
    }

    it('shows columns, indexes and foreign keys of the object', async () => {
        hydrateConnection('connected');
        api.structure.mockResolvedValue({
            columns: [
                { name: 'id', position: 1, dataType: 'integer', nullable: false, default: null, autoIncrement: true, primaryKey: true, length: null, precision: null, scale: null, collation: null, comment: null, generationExpression: null },
                { name: 'customer_id', position: 2, dataType: 'integer', nullable: true, default: null, autoIncrement: false, primaryKey: false, length: null, precision: null, scale: null, collation: null, comment: null, generationExpression: null },
            ],
            indexes: [{ name: 'orders_pkey', columns: ['id'], unique: true, primary: true, method: 'btree', predicate: null }],
            foreignKeys: [
                { name: 'orders_customer_fk', columns: ['customer_id'], referencedTable: { name: 'customers', schema: 'public', database: null }, referencedColumns: ['id'], onUpdate: 'NO ACTION', onDelete: 'SET NULL' },
            ],
        });

        const wrapper = mountActive(tab);
        await flushPromises();

        expect(api.structure).toHaveBeenCalledWith(7, 'shop', 'sales', 'orders', false);
        expect(wrapper.find('h1').text()).toBe('sales.orders');
        expect(wrapper.findAll('[data-testid="columns-table"] tbody tr')).toHaveLength(2);
        expect(wrapper.find('[data-testid="columns-table"]').text()).toContain('auto increment');

        await wrapper.find('[data-section="indexes"]').trigger('click');
        expect(wrapper.find('[data-testid="indexes-table"]').text()).toContain('PRIMARY');

        await wrapper.find('[data-section="foreignKeys"]').trigger('click');
        await wrapper.find('[data-testid="foreign-keys-table"] button').trigger('click');

        const workspace = useWorkspaceStore();
        expect(workspace.activeTab).toMatchObject({
            kind: 'structure',
            title: 'public.customers',
            params: { connectionId: 7, database: 'shop', schema: 'public', table: 'customers' },
        });
    });

    it('refresh bypasses the server cache', async () => {
        hydrateConnection('connected');
        api.structure.mockResolvedValue({ columns: [], indexes: [], foreignKeys: [] });

        const wrapper = mountActive(tab);
        await flushPromises();
        await wrapper.find('header button[title="Reload from the server"]').trigger('click');

        expect(api.structure).toHaveBeenLastCalledWith(7, 'shop', 'sales', 'orders', true);
    });

    it('opens the rows of the object in a data tab', async () => {
        hydrateConnection('connected');
        api.structure.mockResolvedValue({ columns: [], indexes: [], foreignKeys: [] });

        const wrapper = mountActive(tab);
        await flushPromises();
        await wrapper.find('header button[title="Browse and edit the rows"]').trigger('click');

        const opened = useWorkspaceStore().activeTab;
        expect(opened?.kind).toBe('data');
        expect(opened?.params).toMatchObject({ connectionId: 7, database: 'shop', schema: 'sales', table: 'orders' });
    });

    it('offers to connect when the connection is not open', async () => {
        hydrateConnection('disconnected');
        api.structure.mockRejectedValue(new ApiError('Connect to this connection first.', 'not_connected', 409));

        const wrapper = mountActive(tab);
        await flushPromises();

        expect(wrapper.find('[role="alert"]').text()).toContain('Connect to this connection first.');
        expect(wrapper.find('[role="alert"] button').text()).toContain('Connect to Prod PG');
    });

    it('reports tabs whose params are no longer valid', async () => {
        const wrapper = mountActive({ ...tab, params: { connectionId: 'x' } });
        await flushPromises();

        expect(api.structure).not.toHaveBeenCalled();
        expect(wrapper.find('[role="alert"]').text()).toContain('no longer points to a valid object');
    });

    it('does not query the server until the tab is shown', async () => {
        hydrateConnection('connected');
        api.structure.mockResolvedValue({ columns: [], indexes: [], foreignKeys: [] });
        const workspace = useWorkspaceStore();
        const welcome = workspace.open('welcome');
        workspace.tabs = [...workspace.tabs, tab];
        workspace.activeId = welcome.id;

        mount(StructureTab, { props: { tab } });
        await flushPromises();
        expect(api.structure).not.toHaveBeenCalled();

        workspace.activate(tab.id);
        await flushPromises();
        expect(api.structure).toHaveBeenCalledTimes(1);

        // Switching away and back does not reload.
        workspace.activate(welcome.id);
        workspace.activate(tab.id);
        await flushPromises();
        expect(api.structure).toHaveBeenCalledTimes(1);
    });
});
