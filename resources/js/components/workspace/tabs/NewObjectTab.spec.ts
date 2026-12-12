import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import NewObjectTab from '@/components/workspace/tabs/NewObjectTab.vue';
import { objectApi } from '@/services/objects';
import { useConnectionsStore } from '@/stores/connections';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ConnectionProfile } from '@/types';
import type { ObjectEditorInfo } from '@/types/objects';
import type { WorkspaceTab } from '@/types/workspace';

const page = { props: { auth: { permissions: ['structure.view', 'sql.execute', 'schema.modify'] } } };
vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));
vi.mock('@/editor/useMonaco', () => ({ LIGHT_THEME: 'light', DARK_THEME: 'dark', loadMonaco: () => new Promise(() => undefined) }));
vi.mock('@/services/objects', () => ({
    objectApi: { definition: vi.fn(), preview: vi.fn(), apply: vi.fn(), action: vi.fn(), maintenance: vi.fn(), run: vi.fn() },
}));

const api = vi.mocked(objectApi);
const info: ObjectEditorInfo = { kinds: ['view', 'trigger'], rename: [], triggerToggle: false, maintenance: ['analyze', 'vacuum'], definerClause: false };

function tab(kind: string): WorkspaceTab {
    return { id: `new-object:${kind}`, kind: 'new-object', title: 'New', params: { connectionId: 3, database: 'main', schema: null, kind, table: 'orders' } };
}

describe('NewObjectTab', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        vi.clearAllMocks();
        useConnectionsStore().hydrate([
            {
                id: 3,
                name: 'Local SQLite',
                type: 'sqlite',
                supportsSchemas: false,
                objectTypes: ['table', 'view', 'trigger'],
                state: { status: 'connected', connectedAt: null, lastActivityAt: null, serverVersion: null, encrypted: false },
            } as unknown as ConnectionProfile,
        ]);
    });

    function mountActive(current: WorkspaceTab) {
        const workspace = useWorkspaceStore();
        workspace.tabs = [current];
        workspace.activeId = current.id;

        return mount(NewObjectTab, { props: { tab: current } });
    }

    it('starts from the engine template for the table', async () => {
        api.definition.mockResolvedValue({ definition: null, version: null, info, parameters: null });
        const wrapper = mountActive(tab('trigger'));
        await flushPromises();

        expect(api.definition).toHaveBeenCalledWith({ connectionId: 3, database: 'main', schema: null, kind: 'trigger', name: null, table: 'orders', lookupName: null });
        const editor = wrapper.findComponent({ name: 'ObjectEditor' });
        expect(editor.props('definition')).toMatch(/^CREATE TRIGGER "new_trigger" AFTER INSERT ON "orders"/);
        expect(editor.props('version')).toBeNull();
        expect(wrapper.find('[data-testid="object-save"]').text()).toContain('Create');
    });

    it('refuses a kind the engine does not have', async () => {
        api.definition.mockResolvedValue({ definition: null, version: null, info, parameters: null });
        const wrapper = mountActive(tab('procedure'));
        await flushPromises();

        expect(wrapper.find('[role="alert"]').text()).toContain('has no procedures');
    });

    it('after the create it closes and opens the new object', async () => {
        api.definition.mockResolvedValue({ definition: null, version: null, info, parameters: null });
        const wrapper = mountActive(tab('view'));
        await flushPromises();

        wrapper.findComponent({ name: 'ObjectEditor' }).vm.$emit('saved', { connectionId: 3, database: 'main', schema: null, kind: 'view', name: 'v_orders', table: null, lookupName: 'v_orders' });
        await flushPromises();

        const workspace = useWorkspaceStore();
        expect(workspace.tabs.map((open) => open.kind)).toEqual(['definition']);
        expect(workspace.activeTab).toMatchObject({ params: { objectType: 'view', name: 'v_orders' } });
    });
});
