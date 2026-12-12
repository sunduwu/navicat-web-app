import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { useAppCommands } from '@/composables/useAppCommands';
import { useConnectionsStore } from '@/stores/connections';
import { useExportsStore } from '@/stores/exports';
import { useLayoutStore } from '@/stores/layout';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ConnectionProfile } from '@/types';
import type { ExplorerNode } from '@/types/explorer';
import type { MenuActionItem } from '@/types/menu';

const permissions = { value: ['data.export'] };

vi.mock('@inertiajs/vue3', () => ({
    router: { post: vi.fn() },
    usePage: () => ({ props: { auth: { permissions: permissions.value } } }),
}));
vi.mock('@/services/exports', () => ({
    exportsApi: { list: vi.fn(async () => ({ data: [], worker: { status: 'online', extensions: ['zip'] } })), create: vi.fn(), cancel: vi.fn(), remove: vi.fn() },
}));

const table: ExplorerNode = { id: 't', label: 'orders', kind: 'table', expandable: false, location: { connectionId: 4, database: 'shop', schema: null, object: 'orders', objectKind: 'table' } };

function connection(status: 'connected' | 'disconnected'): void {
    useConnectionsStore().hydrate([{ id: 4, name: 'Local', type: 'mariadb', supportsSchemas: false, state: { status } } as unknown as ConnectionProfile]);
}

describe('export commands', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        permissions.value = ['data.export'];
        connection('connected');
    });

    it('the wizard exports what is selected in the explorer', () => {
        const { commands, menus } = useAppCommands();
        const menuItem = () => menus.value.flatMap((menu) => menu.items).find((entry) => entry.type === 'item' && entry.id === 'export') as MenuActionItem;

        expect(commands.exportWizard.unavailable).toContain('Select a table');
        expect(menuItem().unavailable).toContain('Select a table');

        useLayoutStore().explorerSelection = table;
        expect(commands.exportWizard.unavailable).toBeUndefined();
        expect(menuItem().unavailable).toBeUndefined();

        commands.exportWizard.run?.();
        expect(useExportsStore().dialog).toMatchObject({ kind: 'table', connectionId: 4, table: 'orders' });
    });

    it('is not available for a connection that is closed, or without the permission', () => {
        useLayoutStore().explorerSelection = table;
        connection('disconnected');
        expect(useAppCommands().commands.exportWizard.unavailable).toContain('open connection');

        connection('connected');
        permissions.value = [];
        expect(useAppCommands().commands.exportWizard.unavailable).toContain('Export data');
        expect(useAppCommands().commands.openExports.unavailable).toContain('Export data');
    });

    it('opens the Exports tab from the Tools menu', () => {
        const tools = useAppCommands().menus.value.find((menu) => menu.id === 'tools')!;
        const entry = tools.items.find((item) => item.type === 'item' && item.label === 'Exports') as MenuActionItem;
        entry.action!();

        expect(useWorkspaceStore().activeTab?.kind).toBe('exports');
    });
});
