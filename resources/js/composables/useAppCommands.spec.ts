import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { useAppCommands } from '@/composables/useAppCommands';
import { useConnectionsStore } from '@/stores/connections';
import { useBackupsStore } from '@/stores/backups';
import { useExportsStore } from '@/stores/exports';
import { useImportsStore } from '@/stores/imports';
import { useLayoutStore } from '@/stores/layout';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ConnectionProfile } from '@/types';
import type { ExplorerNode } from '@/types/explorer';
import type { MenuActionItem } from '@/types/menu';

const permissions = { value: ['data.export'] };
const engines = { value: [] as unknown[] };

vi.mock('@inertiajs/vue3', () => ({
    router: { post: vi.fn() },
    usePage: () => ({ props: { auth: { permissions: permissions.value }, engines: engines.value } }),
}));
vi.mock('@/services/imports', () => ({
    importsApi: { list: vi.fn(async () => ({ data: [], worker: { status: 'online', extensions: [] } })), create: vi.fn(), cancel: vi.fn(), remove: vi.fn() },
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

describe('import commands', () => {
    const database: ExplorerNode = { id: 'd', label: 'shop', kind: 'database', expandable: true, location: { connectionId: 4, database: 'shop' } };

    beforeEach(() => {
        setActivePinia(createPinia());
        permissions.value = ['data.import', 'records.modify', 'schema.modify', 'sql.execute'];
        connection('connected');
    });

    it('the wizard imports into what is selected in the explorer', () => {
        expect(useAppCommands().commands.importWizard.unavailable).toContain('Select a table');

        useLayoutStore().explorerSelection = table;
        const { commands } = useAppCommands();
        expect(commands.importWizard.unavailable).toBeUndefined();
        commands.importWizard.run?.();
        expect(useImportsStore().wizard).toEqual({ kind: 'table', connectionId: 4, database: 'shop', schema: null, table: 'orders' });

        useLayoutStore().explorerSelection = database;
        useAppCommands().commands.importWizard.run?.();
        expect(useImportsStore().wizard).toMatchObject({ kind: 'new-table', database: 'shop' });
    });

    it('is not available for a closed connection, or without the permissions', () => {
        useLayoutStore().explorerSelection = table;
        connection('disconnected');
        expect(useAppCommands().commands.importWizard.unavailable).toContain('open connection');

        connection('connected');
        permissions.value = ['data.import'];
        expect(useAppCommands().commands.importWizard.unavailable).toBe('Requires the “Modify records” permission');
        permissions.value = [];
        expect(useAppCommands().commands.openImports.unavailable).toContain('Import data');
    });

    it('opens the Imports tab from the Tools menu', () => {
        const tools = useAppCommands().menus.value.find((menu) => menu.id === 'tools')!;
        const entry = tools.items.find((item) => item.type === 'item' && item.label === 'Imports') as MenuActionItem;
        entry.action!();

        expect(useWorkspaceStore().activeTab?.kind).toBe('imports');
    });
});

describe('administration commands (Phase 9A)', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        connection('connected');
    });

    const administration = () => useAppCommands().menus.value.find((menu) => menu.id === 'administration');

    it('is hidden from users who may neither manage users nor read the audit log', () => {
        permissions.value = ['structure.view', 'sql.execute'];

        expect(administration()).toBeUndefined();
        expect(useAppCommands().commands.userManagement.unavailable).toBe('Requires the “Manage users” permission');
    });

    it('opens the tabs the user may use, and says why the others are unavailable', () => {
        permissions.value = ['structure.view', 'audit.view'];
        const items = (administration()?.items ?? []).filter((entry): entry is MenuActionItem => entry.type === 'item');

        expect(items.map((entry) => entry.id)).toEqual(['users', 'roles', 'audit']);
        expect(items[0]!.unavailable).toBe('Requires the “Manage users” permission');
        items[2]!.action?.();
        expect(useWorkspaceStore().activeTab?.kind).toBe('audit');

        permissions.value = ['users.manage'];
        useAppCommands().commands.userManagement.run?.();
        expect(useWorkspaceStore().activeTab?.kind).toBe('users');
    });

    it('a read share keeps the import wizard closed for its connection', () => {
        permissions.value = ['data.import', 'records.modify', 'data.export'];
        useConnectionsStore().hydrate([
            { id: 4, name: 'Shared', type: 'mariadb', supportsSchemas: false, access: 'read', permissions: ['structure.view', 'data.export'], state: { status: 'connected' } } as unknown as ConnectionProfile,
        ]);
        useLayoutStore().explorerSelection = table;

        expect(useAppCommands().commands.importWizard.unavailable).toBe('Requires the “Import data” permission');
        expect(useAppCommands().commands.exportWizard.unavailable).toBeUndefined();
    });
});

describe('server monitor command', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        permissions.value = ['server.monitor'];
        engines.value = [{ type: 'sqlite', label: 'SQLite', monitor: { available: false, reason: 'SQLite has no server to monitor.' } }];
        useConnectionsStore().hydrate([
            { id: 9, name: 'Pg', type: 'pgsql', supportsSchemas: true, permissions: ['server.monitor'], state: { status: 'disconnected' } },
            { id: 10, name: 'Shared', type: 'pgsql', supportsSchemas: true, permissions: ['structure.view'], state: { status: 'connected' } },
            { id: 11, name: 'File', type: 'sqlite', supportsSchemas: false, permissions: ['server.monitor'], state: { status: 'connected' } },
        ] as unknown as ConnectionProfile[]);
    });
    const select = (connectionId: number) => (useLayoutStore().explorerSelection = { id: 'c', label: 'c', kind: 'connection', expandable: true, location: { connectionId } } as ExplorerNode);

    it('opens one tab for each selected connection', () => {
        const { commands, menus } = useAppCommands();
        const inTools = () => menus.value.find((menu) => menu.id === 'tools')!.items.find((entry) => entry.type === 'item' && entry.id === 'server-monitor') as MenuActionItem;
        expect(inTools().unavailable).toBe('Select a connection in the explorer first');

        select(9);
        expect(inTools().unavailable).toBeUndefined();
        commands.serverMonitor.run?.();
        commands.serverMonitor.run?.();
        expect(useWorkspaceStore().tabs.filter((tab) => tab.kind === 'monitor')).toHaveLength(1);
        expect(useWorkspaceStore().activeTab).toMatchObject({ id: 'monitor:9', title: 'Monitor: Pg', params: { connectionId: 9 } });
    });

    it('says why a connection cannot be monitored', () => {
        select(10);
        expect(useAppCommands().commands.serverMonitor.unavailable).toBe('Requires the “Monitor servers” permission');
        select(11);
        expect(useAppCommands().commands.serverMonitor.unavailable).toBe('SQLite has no server to monitor.');
    });
});

describe('backup commands', () => {
    const database = (connectionId: number): ExplorerNode => ({ id: 'd', label: 'shop', kind: 'database', expandable: true, location: { connectionId, database: 'shop' } });
    const engine = (type: string, backup: { available: boolean; reason: string | null }) => ({ type, label: type, backup: { ...backup, tools: [] } });

    beforeEach(() => {
        setActivePinia(createPinia());
        permissions.value = ['database.backup', 'database.restore'];
        engines.value = [
            engine('sqlsrv', { available: false, reason: 'SQL Server backups are written by the server itself and are not available in DB Studio.' }),
            engine('pgsql', { available: true, reason: null }),
        ];
        useConnectionsStore().hydrate([
            { id: 8, name: 'Sql', type: 'sqlsrv', supportsSchemas: true, permissions: ['database.backup'], state: { status: 'connected' } },
            { id: 9, name: 'Pg', type: 'pgsql', supportsSchemas: true, permissions: ['database.backup', 'database.restore'], state: { status: 'connected' } },
            { id: 10, name: 'Shared', type: 'pgsql', supportsSchemas: true, permissions: ['sql.execute'], state: { status: 'connected' } },
        ] as unknown as ConnectionProfile[]);
    });

    it('Backup is disabled with the engine reason, and opens the dialog for an owner on PostgreSQL', () => {
        expect(useAppCommands().commands.backup.unavailable).toContain('Select a database');

        useLayoutStore().explorerSelection = database(8);
        expect(useAppCommands().commands.backup.unavailable).toBe('SQL Server backups are written by the server itself and are not available in DB Studio.');

        useLayoutStore().explorerSelection = database(10);
        expect(useAppCommands().commands.backup.unavailable).toContain('owner');

        useLayoutStore().explorerSelection = database(9);
        const { commands } = useAppCommands();
        expect(commands.backup.unavailable).toBeUndefined();
        commands.backup.run?.();
        expect(useBackupsStore().dialog).toEqual({ connectionId: 9, database: 'shop', schema: null });
    });

    it('Restore opens the Backups tab, and both need their permission', () => {
        useAppCommands().commands.restore.run?.();
        expect(useWorkspaceStore().activeTab?.kind).toBe('backups');

        permissions.value = [];
        const { commands } = useAppCommands();
        expect(commands.backup.unavailable).toBe('Requires the “Backup databases” permission');
        expect(commands.restore.unavailable).toBe('Requires the “Restore databases” permission');
    });
});
