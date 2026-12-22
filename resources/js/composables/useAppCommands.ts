import { router, usePage } from '@inertiajs/vue3';
import {
    Activity,
    ArchiveRestore,
    Braces,
    Cable,
    Database,
    Download,
    Eye,
    FileDown,
    FileUp,
    HardDrive,
    Info,
    Keyboard,
    LogOut,
    Monitor,
    Moon,
    PanelBottom,
    PanelLeft,
    ScrollText,
    Search,
    Settings,
    ShieldCheck,
    SquareTerminal,
    Sun,
    Table2,
    Upload,
    Users,
    X,
} from 'lucide-vue-next';
import { computed, type Component } from 'vue';
import { openMonitor } from '@/composables/useObjectTabs';
import { queryParams, useQueryTabs } from '@/composables/useQueryTabs';
import { useTheme } from '@/composables/useTheme';
import { useConnectionsStore } from '@/stores/connections';
import { useBackupsStore } from '@/stores/backups';
import { useExportsStore } from '@/stores/exports';
import { useImportsStore } from '@/stores/imports';
import { useLayoutStore } from '@/stores/layout';
import { useWorkspaceStore } from '@/stores/workspace';
import type { DatabaseEngine } from '@/types';
import type { BackupTarget } from '@/types/backups';
import type { MenuActionItem, MenuDefinition } from '@/types/menu';
import type { ExportTarget } from '@/types/exports';
import { BACKUP_HINT, RESTORE_HINT, backupHint } from '@/utils/backups';
import { monitorHint } from '@/utils/monitor';
import { EXPORT_HINT, exportTarget } from '@/utils/exportMenus';
import { importHint, importTargets } from '@/utils/importMenus';
import { routes } from '@/utils/routes';

export interface AppCommand {
    id: string;
    label: string;
    icon?: Component;
    shortcut?: string;
    /** Why the command cannot run from here (not implemented yet, or offered elsewhere). */
    unavailable?: string;
    run?: () => void;
}

/** Display form of each shortcut; the matching handlers are registered in AppLayout. */
export const SHORTCUTS = {
    toggleExplorer: 'Ctrl+B',
    toggleOutput: 'Ctrl+J',
    focusExplorerSearch: '/',
    closeTab: 'Alt+W',
    closeAllTabs: 'Alt+Shift+W',
    nextTab: 'Alt+]',
    previousTab: 'Alt+[',
    toggleTheme: 'Ctrl+Shift+L',
    openSettings: 'Ctrl+,',
    openShortcuts: 'F1',
    newQuery: 'Alt+Q',
} as const;

/** SQL editor keys; handled by the editor itself, listed in the Keyboard Shortcuts tab. */
export const EDITOR_SHORTCUTS: { label: string; shortcut: string }[] = [
    { label: 'Run script (or the selection)', shortcut: 'Ctrl+Enter' },
    { label: 'Run script (or the selection)', shortcut: 'F5' },
    { label: 'Run the statement at the cursor', shortcut: 'Ctrl+Shift+Enter' },
    { label: 'Stop the running query', shortcut: 'Ctrl+Shift+C' },
    { label: 'Format SQL', shortcut: 'Ctrl+Shift+F' },
    { label: 'Save script', shortcut: 'Ctrl+S' },
    { label: 'Suggestions', shortcut: 'Ctrl+Space' },
];

/** New objects need a database or schema, which only the explorer's menus know. */
const FROM_EXPLORER = 'Right-click a database or schema in the explorer to create one';

/**
 * Every user-triggerable action in the shell, defined once and reused by the menu bar,
 * toolbar, context menus and keyboard shortcuts so behaviour never diverges.
 */
export function useAppCommands() {
    const workspace = useWorkspaceStore();
    const layout = useLayoutStore();
    const connections = useConnectionsStore();
    const exports = useExportsStore();
    const imports = useImportsStore();
    const theme = useTheme();
    const page = usePage();
    const canManageConnections = page.props.auth?.permissions?.includes('connections.manage') ?? false;
    const canExecuteSql = page.props.auth?.permissions?.includes('sql.execute') ?? false;
    const permissions: string[] = page.props.auth?.permissions ?? [];
    const canExport = permissions.includes('data.export');
    const canImport = permissions.includes('data.import');
    const canManageUsers = permissions.includes('users.manage');
    const canViewAudit = permissions.includes('audit.view');
    const canBackup = permissions.includes('database.backup');
    const canRestore = permissions.includes('database.restore');
    const backups = useBackupsStore();
    const { openQuery } = useQueryTabs();

    /** A connection's effective permissions (Phase 9A), else the account's. */
    function permissionsOn(connectionId: number): string[] {
        const profile = connections.byId(connectionId);

        return Array.isArray(profile?.permissions) ? profile.permissions : permissions;
    }

    /** What the explorer's selection exports, while its connection is open. */
    const wizardTarget = computed<ExportTarget | null>(() => {
        const node = layout.explorerSelection;
        const profile = node?.location ? connections.byId(node.location.connectionId) : undefined;

        return profile?.state.status === 'connected' ? exportTarget(node, profile.supportsSchemas) : null;
    });

    /** What the explorer's selection imports into (a table, else a new table), while its connection is open. */
    const importTarget = computed(() => {
        const node = layout.explorerSelection;
        const profile = node?.location ? connections.byId(node.location.connectionId) : undefined;

        return profile?.state.status === 'connected' ? (importTargets(node, profile.supportsSchemas)[0] ?? null) : null;
    });

    /** The database of the explorer's selection, while its connection is open. */
    const backupTarget = computed<BackupTarget | null>(() => {
        const location = layout.explorerSelection?.location;
        const profile = location ? connections.byId(location.connectionId) : undefined;

        return profile?.state.status === 'connected' && location?.database !== undefined
            ? { connectionId: profile.id, database: location.database, schema: profile.supportsSchemas ? (location.schema ?? null) : null }
            : null;
    });

    /** The connection of whatever is selected in the explorer. */
    const monitorTarget = computed(() => {
        const location = layout.explorerSelection?.location;

        return location ? connections.byId(location.connectionId) : undefined;
    });

    /** Why the selection cannot be backed up: the permission, the selection, the engine, then the connection's own rules. */
    function backupUnavailable(target: BackupTarget | null): string | undefined {
        if (!canBackup) {
            return BACKUP_HINT;
        }
        if (target === null) {
            return 'Select a database of an open connection in the explorer first';
        }

        const hint = backupHint(connections.byId(target.connectionId)?.type, (page.props as { engines?: DatabaseEngine[] }).engines ?? []);
        if (hint !== null) {
            return hint;
        }

        return permissionsOn(target.connectionId).includes('database.backup') ? undefined : 'Only the connection’s owner may back it up';
    }

    /** A new query tab on the connection and database of the active tab, if it has one. */
    function newQuery(): void {
        const params = workspace.activeTab ? queryParams(workspace.activeTab.params) : null;
        const connectionId = params?.connectionId ?? null;

        openQuery({
            connectionId: connectionId !== null && connections.byId(connectionId) ? connectionId : null,
            database: connectionId !== null ? (params?.database ?? null) : null,
        });
    }

    const commands = {
        newConnection: {
            id: 'new-connection',
            label: 'New Connection…',
            icon: Cable,
            unavailable: canManageConnections ? undefined : 'Requires the “Manage connections” permission',
            run: canManageConnections ? () => connections.openCreate() : undefined,
        } as AppCommand,
        newQuery: {
            id: 'new-query',
            label: 'New Query',
            icon: SquareTerminal,
            shortcut: SHORTCUTS.newQuery,
            unavailable: canExecuteSql ? undefined : 'Requires the “Execute SQL” permission',
            run: canExecuteSql ? newQuery : undefined,
        } as AppCommand,
        newTable: { id: 'new-table', label: 'New Table', icon: Table2, unavailable: FROM_EXPLORER },
        newView: { id: 'new-view', label: 'New View', icon: Eye, unavailable: FROM_EXPLORER },
        newFunction: { id: 'new-function', label: 'New Function', icon: Braces, unavailable: FROM_EXPLORER },
        importWizard: {
            id: 'import',
            label: 'Import Wizard…',
            icon: Upload,
            /** A getter: it depends on what is selected in the explorer. */
            get unavailable(): string | undefined {
                if (!canImport) {
                    return importHint('table', permissions);
                }

                const target = importTarget.value;
                // Phase 9A: the target connection's own permissions (its share).
                const onTarget = target ? permissionsOn(target.connectionId) : permissions;

                return target
                    ? importHint(target.kind, onTarget)
                    : 'Select a table, or the place of its tables (a database or schema), of an open connection in the explorer first';
            },
            run: () => importTarget.value && imports.openWizard(importTarget.value),
        } as AppCommand,
        exportWizard: {
            id: 'export',
            label: 'Export Wizard…',
            icon: Download,
            /** A getter: it depends on what is selected in the explorer. */
            get unavailable(): string | undefined {
                if (!canExport) {
                    return EXPORT_HINT;
                }
                if (wizardTarget.value && !permissionsOn(wizardTarget.value.connectionId).includes('data.export')) {
                    return EXPORT_HINT;
                }

                return wizardTarget.value ? undefined : 'Select a table, a view or the place of its tables (a database or schema) of an open connection in the explorer first';
            },
            run: () => wizardTarget.value && exports.openDialog(wizardTarget.value),
        } as AppCommand,
        openExports: {
            id: 'open-exports',
            label: 'Exports',
            icon: FileDown,
            unavailable: canExport ? undefined : EXPORT_HINT,
            run: canExport ? () => workspace.open('exports') : undefined,
        } as AppCommand,
        openImports: {
            id: 'open-imports',
            label: 'Imports',
            icon: FileUp,
            unavailable: canImport ? undefined : importHint('table', []),
            run: canImport ? () => workspace.open('imports') : undefined,
        } as AppCommand,
        // Phase 9B: a backup of the database selected in the explorer; restores start from the Backups tab.
        backup: {
            id: 'backup',
            label: 'Backup…',
            icon: HardDrive,
            /** A getter: it depends on what is selected in the explorer. */
            get unavailable(): string | undefined {
                return backupUnavailable(backupTarget.value);
            },
            run: () => backupTarget.value && backups.openDialog(backupTarget.value),
        } as AppCommand,
        restore: {
            id: 'restore',
            label: 'Restore…',
            icon: ArchiveRestore,
            unavailable: canRestore ? undefined : RESTORE_HINT,
            run: canRestore ? () => workspace.open('backups') : undefined,
        } as AppCommand,
        openBackups: {
            id: 'open-backups',
            label: 'Backups',
            icon: HardDrive,
            unavailable: canBackup || canRestore ? undefined : BACKUP_HINT,
            run: canBackup || canRestore ? () => workspace.open('backups') : undefined,
        } as AppCommand,
        // Phase 9C: what runs on the server of the connection selected in the explorer.
        serverMonitor: {
            id: 'server-monitor',
            label: 'Server Monitor…',
            icon: Activity,
            get unavailable(): string | undefined {
                return monitorTarget.value ? monitorHint(monitorTarget.value, (page.props as { engines?: DatabaseEngine[] }).engines ?? [], permissions) : 'Select a connection in the explorer first';
            },
            run: () => monitorTarget.value && openMonitor(monitorTarget.value),
        } as AppCommand,
        // Phase 9A: administration tabs.
        userManagement: {
            id: 'users',
            label: 'Users…',
            icon: Users,
            unavailable: canManageUsers ? undefined : 'Requires the “Manage users” permission',
            run: canManageUsers ? () => workspace.open('users') : undefined,
        } as AppCommand,
        openRoles: {
            id: 'roles',
            label: 'Roles & Permissions…',
            icon: ShieldCheck,
            unavailable: canManageUsers ? undefined : 'Requires the “Manage users” permission',
            run: canManageUsers ? () => workspace.open('roles') : undefined,
        } as AppCommand,
        openAudit: {
            id: 'audit',
            label: 'Audit Log…',
            icon: ScrollText,
            unavailable: canViewAudit ? undefined : 'Requires the “View audit log” permission',
            run: canViewAudit ? () => workspace.open('audit') : undefined,
        } as AppCommand,

        openWelcome: { id: 'open-welcome', label: 'Welcome', icon: Info, run: () => workspace.open('welcome') },
        openEngines: {
            id: 'open-engines',
            label: 'Database Engines',
            icon: Database,
            run: () => workspace.open('engines'),
        },
        openShortcuts: {
            id: 'open-shortcuts',
            label: 'Keyboard Shortcuts',
            icon: Keyboard,
            shortcut: SHORTCUTS.openShortcuts,
            run: () => workspace.open('shortcuts'),
        },
        openSettings: {
            id: 'open-settings',
            label: 'Settings',
            icon: Settings,
            shortcut: SHORTCUTS.openSettings,
            run: () => workspace.open('settings'),
        },

        closeTab: {
            id: 'close-tab',
            label: 'Close Tab',
            icon: X,
            shortcut: SHORTCUTS.closeTab,
            run: () => workspace.activeId && workspace.close(workspace.activeId),
        },
        closeAllTabs: {
            id: 'close-all-tabs',
            label: 'Close All Tabs',
            shortcut: SHORTCUTS.closeAllTabs,
            run: () => workspace.closeAll(),
        },
        nextTab: { id: 'next-tab', label: 'Next Tab', shortcut: SHORTCUTS.nextTab, run: () => workspace.cycle(1) },
        previousTab: {
            id: 'previous-tab',
            label: 'Previous Tab',
            shortcut: SHORTCUTS.previousTab,
            run: () => workspace.cycle(-1),
        },

        toggleExplorer: {
            id: 'toggle-explorer',
            label: 'Database Explorer',
            icon: PanelLeft,
            shortcut: SHORTCUTS.toggleExplorer,
            run: () => layout.toggleExplorer(),
        },
        toggleOutput: {
            id: 'toggle-output',
            label: 'Messages Panel',
            icon: PanelBottom,
            shortcut: SHORTCUTS.toggleOutput,
            run: () => layout.toggleOutput(),
        },
        focusExplorerSearch: {
            id: 'focus-explorer-search',
            label: 'Find in Explorer',
            icon: Search,
            shortcut: SHORTCUTS.focusExplorerSearch,
            run: () => layout.focusExplorerSearch(),
        },

        themeLight: { id: 'theme-light', label: 'Light', icon: Sun, run: () => theme.setPreference('light') },
        themeDark: { id: 'theme-dark', label: 'Dark', icon: Moon, run: () => theme.setPreference('dark') },
        themeSystem: {
            id: 'theme-system',
            label: 'Use System Setting',
            icon: Monitor,
            run: () => theme.setPreference('system'),
        },
        toggleTheme: {
            id: 'toggle-theme',
            label: 'Toggle Theme',
            shortcut: SHORTCUTS.toggleTheme,
            run: () => theme.toggle(),
        },

        logout: { id: 'logout', label: 'Log Out', icon: LogOut, run: () => router.post(routes.logout()) },
    } satisfies Record<string, AppCommand>;

    function item(command: AppCommand, extra: Partial<MenuActionItem> = {}): MenuActionItem {
        return {
            type: 'item',
            id: command.id,
            label: command.label,
            icon: command.icon,
            shortcut: command.shortcut,
            unavailable: command.unavailable,
            action: command.run,
            ...extra,
        };
    }

    const menus = computed<MenuDefinition[]>(() => [
        {
            id: 'file',
            label: 'File',
            items: [
                item(commands.newConnection),
                item(commands.newQuery),
                { type: 'separator' },
                item(commands.closeTab, { disabled: workspace.activeTab === null }),
                item(commands.closeAllTabs, { disabled: workspace.tabs.length === 0 }),
                { type: 'separator' },
                item(commands.openSettings),
                { type: 'separator' },
                item(commands.logout),
            ],
        },
        {
            id: 'view',
            label: 'View',
            items: [
                item(commands.toggleExplorer, { checked: layout.explorerVisible }),
                item(commands.toggleOutput, { checked: layout.outputVisible }),
                item(commands.focusExplorerSearch),
                { type: 'separator' },
                { type: 'heading', label: 'Theme' },
                item(commands.themeLight, { checked: theme.preference.value === 'light', icon: undefined }),
                item(commands.themeDark, { checked: theme.preference.value === 'dark', icon: undefined }),
                item(commands.themeSystem, { checked: theme.preference.value === 'system', icon: undefined }),
            ],
        },
        {
            id: 'objects',
            label: 'Objects',
            items: [item(commands.newTable), item(commands.newView), item(commands.newFunction)],
        },
        {
            id: 'tools',
            label: 'Tools',
            items: [
                item(commands.importWizard),
                item(commands.exportWizard),
                item(commands.openExports),
                item(commands.openImports),
                { type: 'separator' },
                item(commands.backup),
                item(commands.restore),
                item(commands.openBackups),
                { type: 'separator' },
                item(commands.serverMonitor),
            ],
        },
        // Phase 9A: shown to users who may manage users or read the audit log.
        ...(canManageUsers || canViewAudit
            ? [
                  {
                      id: 'administration',
                      label: 'Administration',
                      items: [item(commands.userManagement), item(commands.openRoles), { type: 'separator' } as const, item(commands.openAudit)],
                  } as MenuDefinition,
              ]
            : []),
        {
            id: 'window',
            label: 'Window',
            items: [
                item(commands.nextTab, { disabled: workspace.tabs.length < 2 }),
                item(commands.previousTab, { disabled: workspace.tabs.length < 2 }),
                ...(workspace.tabs.length > 0 ? [{ type: 'separator' } as const] : []),
                ...workspace.tabs.map(
                    (tab): MenuActionItem => ({
                        type: 'item',
                        id: `window-tab-${tab.id}`,
                        label: tab.title,
                        checked: tab.id === workspace.activeId,
                        action: () => workspace.activate(tab.id),
                    }),
                ),
            ],
        },
        {
            id: 'help',
            label: 'Help',
            items: [item(commands.openWelcome), item(commands.openEngines), item(commands.openShortcuts)],
        },
    ]);

    return { commands, menus, item };
}
