import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ObjectTab from '@/components/workspace/tabs/ObjectTab.vue';
import { explorerApi } from '@/services/explorer';
import { ApiError } from '@/services/http';
import { objectApi } from '@/services/objects';
import { useConnectionsStore } from '@/stores/connections';
import { useLayoutStore } from '@/stores/layout';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ConnectionProfile } from '@/types';
import type { ObjectEditorInfo } from '@/types/objects';
import type { WorkspaceTab } from '@/types/workspace';

const page = { props: { auth: { permissions: ['structure.view', 'sql.execute', 'schema.modify'] }, engines: [] as { type: string; label: string; closedFeatures: string[] }[] } };
vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));

// The editor itself is covered by ObjectEditor.spec; here Monaco never loads.
vi.mock('@/editor/useMonaco', () => ({ LIGHT_THEME: 'light', DARK_THEME: 'dark', loadMonaco: () => new Promise(() => undefined) }));

vi.mock('@/services/explorer', () => ({ explorerApi: { definition: vi.fn() } }));

vi.mock('@/services/objects', () => ({
    objectApi: { definition: vi.fn(), preview: vi.fn(), apply: vi.fn(), action: vi.fn(), maintenance: vi.fn(), run: vi.fn() },
}));

const api = vi.mocked(objectApi);

const info: ObjectEditorInfo = { kinds: ['view', 'materialized_view', 'procedure', 'function', 'trigger'], rename: ['view'], triggerToggle: true, maintenance: ['analyze'], definerClause: false };

const routineTab: WorkspaceTab = {
    id: 'definition:x',
    kind: 'definition',
    title: 'sales.order_total()',
    params: { connectionId: 7, database: 'shop', schema: 'sales', objectType: 'function', name: 'order_total', lookupName: '16422', table: null, arguments: 'p_id integer' },
};

const triggerTab: WorkspaceTab = {
    id: 'definition:y',
    kind: 'definition',
    title: 'sales.orders_touch',
    params: { connectionId: 7, database: 'shop', schema: 'sales', objectType: 'trigger', name: 'orders_touch', lookupName: 'orders_touch', table: 'orders', arguments: null },
};

const viewTab: WorkspaceTab = {
    id: 'definition:z',
    kind: 'definition',
    title: 'sales.big_orders',
    params: { connectionId: 7, database: 'shop', schema: 'sales', objectType: 'view', name: 'big_orders', lookupName: 'big_orders', table: null, arguments: null },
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

describe('ObjectTab', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        page.props.auth.permissions = ['structure.view', 'sql.execute', 'schema.modify'];
        page.props.engines = [];
    });

    function mountActive(tab: WorkspaceTab) {
        const workspace = useWorkspaceStore();
        workspace.tabs = [...workspace.tabs.filter((existing) => existing.id !== tab.id), tab];
        workspace.activeId = tab.id;

        return mount(ObjectTab, { props: { tab } });
    }

    it('loads a routine by its lookup name into the editor', async () => {
        hydrateConnection();
        api.definition.mockResolvedValue({ definition: 'CREATE FUNCTION sales.order_total(p_id integer) …', version: 'v'.repeat(64), info, parameters: [] });

        const wrapper = mountActive(routineTab);
        await flushPromises();

        expect(api.definition).toHaveBeenCalledWith({ connectionId: 7, database: 'shop', schema: 'sales', kind: 'function', name: 'order_total', table: null, lookupName: '16422' });
        expect(wrapper.find('h1').text()).toBe('sales.order_total(p_id integer)');
        expect(wrapper.find('[data-testid="object-editor"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="object-save"]').exists()).toBe(true);

        await wrapper.findAll('header button').find((button) => button.text().includes('Refresh'))!.trigger('click');
        expect(api.definition).toHaveBeenCalledTimes(2);
    });

    it('opens views too, read-only without schema.modify', async () => {
        page.props.auth.permissions = ['structure.view'];
        hydrateConnection();
        api.definition.mockResolvedValue({ definition: 'CREATE OR REPLACE VIEW sales.big_orders AS SELECT 1', version: 'v'.repeat(64), info, parameters: null });

        const wrapper = mountActive(viewTab);
        await flushPromises();

        expect(api.definition).toHaveBeenCalledWith(expect.objectContaining({ kind: 'view', name: 'big_orders' }));
        expect(wrapper.find('[data-testid="object-save"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Modify Schema');
    });

    it('says so when the account may not read the body', async () => {
        hydrateConnection();
        api.definition.mockResolvedValue({ definition: '', version: 'e'.repeat(64), info, parameters: null });

        const wrapper = mountActive(routineTab);
        await flushPromises();

        expect(wrapper.find('[data-testid="definition-hidden"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="object-editor"]').exists()).toBe(false);
    });

    it('links a trigger to the structure of its table', async () => {
        hydrateConnection();
        api.definition.mockResolvedValue({ definition: 'CREATE TRIGGER orders_touch …', version: 'v'.repeat(64), info, parameters: null });

        const wrapper = mountActive(triggerTab);
        await flushPromises();

        expect(api.definition).toHaveBeenCalledWith(expect.objectContaining({ kind: 'trigger', name: 'orders_touch', table: 'orders' }));

        await wrapper.find('header p button').trigger('click');
        expect(useWorkspaceStore().activeTab).toMatchObject({ kind: 'structure', params: { schema: 'sales', table: 'orders' } });
    });

    it('offers to connect and reports missing objects', async () => {
        hydrateConnection('disconnected');
        api.definition.mockRejectedValueOnce(new ApiError('Connect to this connection first.', 'not_connected', 409));

        const wrapper = mountActive(routineTab);
        await flushPromises();
        expect(wrapper.find('[role="alert"] button').text()).toContain('Connect to Prod PG');

        api.definition.mockRejectedValueOnce(new ApiError('“order_total” was not found.', 'object_not_found', 404));
        const missing = mountActive(routineTab);
        await flushPromises();
        expect(missing.find('[role="alert"]').text()).toContain('was not found');
    });

    it('a save under a new name closes the tab and opens the new object', async () => {
        hydrateConnection();
        api.definition.mockResolvedValue({ definition: 'CREATE VIEW sales.big_orders AS SELECT 1', version: 'v'.repeat(64), info, parameters: null });
        const wrapper = mountActive(viewTab);
        await flushPromises();
        const reload = vi.spyOn(useLayoutStore(), 'requestExplorerReload');

        wrapper.findComponent({ name: 'ObjectEditor' }).vm.$emit('saved', { connectionId: 7, database: 'shop', schema: 'sales', kind: 'view', name: 'bigger_orders', table: null, lookupName: 'bigger_orders' });
        await flushPromises();

        const workspace = useWorkspaceStore();
        expect(workspace.tabs.some((tab) => tab.id === viewTab.id)).toBe(false);
        expect(workspace.activeTab).toMatchObject({ kind: 'definition', params: { objectType: 'view', name: 'bigger_orders' } });
        expect(reload).toHaveBeenCalledWith(7, 'shop', 'sales', 'view');
    });

    it('Refresh asks before it discards unsaved edits', async () => {
        hydrateConnection();
        api.definition.mockResolvedValue({ definition: 'CREATE VIEW sales.big_orders AS SELECT 1', version: 'v'.repeat(64), info, parameters: null });
        const wrapper = mountActive(viewTab);
        await flushPromises();
        vi.spyOn(useConnectionsStore(), 'refreshOne').mockResolvedValue(undefined);
        const editor = wrapper.findComponent({ name: 'ObjectEditor' });
        const element = editor.element;
        const state = (editor.vm as unknown as { $: { setupState: { editorState: { text: { value: string }; dirty: { value: boolean } } } } }).$.setupState.editorState;
        state.text.value = 'CREATE VIEW sales.big_orders AS SELECT 2';
        const refresh = () => wrapper.findAll('header button').find((button) => button.text().includes('Refresh'))!.trigger('click');

        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        await refresh();
        await flushPromises();
        expect(confirm).toHaveBeenCalledTimes(1);
        expect(api.definition).toHaveBeenCalledTimes(1);

        // Confirmed, but the server cannot be reached: the edits stay on screen.
        confirm.mockReturnValue(true);
        api.definition.mockRejectedValueOnce(new ApiError('Connect to this connection first.', 'not_connected', 409));
        await refresh();
        await flushPromises();
        expect(wrapper.find('[role="alert"]').text()).toContain('Connect to this connection first.');
        expect(wrapper.find('[data-testid="object-editor"]').element).toBe(element);
        expect(state.text.value).toContain('SELECT 2');

        // Confirmed and loaded: the edits are gone, also when the server's definition is the same.
        await refresh();
        await flushPromises();
        expect(state.dirty.value).toBe(false);
        confirm.mockRestore();
    });

    it('shows the definition read-only on an engine without the object editor', async () => {
        useConnectionsStore().hydrate([
            { id: 7, name: 'Ora', type: 'oracle', supportsSchemas: true, state: { status: 'connected' } } as unknown as ConnectionProfile,
        ]);
        page.props.engines = [{ type: 'oracle', label: 'Oracle Database', closedFeatures: ['designer', 'objectEditor', 'export', 'import'] }];
        vi.mocked(explorerApi).definition.mockResolvedValue({ definition: 'CREATE OR REPLACE TRIGGER "SALES"."ORDERS_TOUCH" BEFORE INSERT ON orders BEGIN NULL; END;' });

        const wrapper = mountActive(triggerTab);
        await flushPromises();

        expect(api.definition).not.toHaveBeenCalled();
        expect(vi.mocked(explorerApi).definition).toHaveBeenCalledWith(7, { database: 'shop', schema: 'sales', type: 'trigger', name: 'orders_touch', table: 'orders' }, false);
        expect(wrapper.find('[data-testid="definition-text"]').text()).toContain('BEFORE INSERT ON orders');
        expect(wrapper.find('[data-testid="editor-unavailable"]').text()).toBe('The object editor is not available for Oracle Database yet.');
        expect(wrapper.findComponent({ name: 'ObjectEditor' }).exists()).toBe(false);
    });
});

