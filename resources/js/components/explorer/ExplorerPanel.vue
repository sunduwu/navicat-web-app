<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import {
    Activity,
    ArchiveRestore,
    Cable,
    CalendarClock,
    Copy,
    CopyPlus,
    Eraser,
    FileCode2,
    FileSearch,
    HardDrive,
    ListCollapse,
    Pencil,
    Plug,
    PlugZap,
    Plus,
    RefreshCw,
    RotateCw,
    Search,
    Share2,
    SquarePlus,
    SquareTerminal,
    Table2,
    TextSearch,
    TextCursorInput,
    Trash2,
    Unplug,
    X,
} from 'lucide-vue-next';
import { computed, nextTick, ref, toRef, watch } from 'vue';
import ConfirmDeleteConnectionDialog from '@/components/dialogs/ConfirmDeleteConnectionDialog.vue';
import ConnectionDialog from '@/components/dialogs/ConnectionDialog.vue';
import ShareConnectionDialog from '@/components/dialogs/ShareConnectionDialog.vue';
import TableActionDialog from '@/components/dialogs/TableActionDialog.vue';
import MaintenanceDialog from '@/components/objects/MaintenanceDialog.vue';
import ObjectActionDialog from '@/components/objects/ObjectActionDialog.vue';
import EngineStatusList from '@/components/explorer/EngineStatusList.vue';
import ExplorerSearchResults from '@/components/explorer/ExplorerSearchResults.vue';
import ExplorerTree from '@/components/explorer/ExplorerTree.vue';
import { useAppCommands } from '@/composables/useAppCommands';
import { profileCan } from '@/composables/useConnectionPermissions';
import { isShared, sharedDetail, sortWithSharedLast } from '@/utils/connectionSharing';
import { useContextMenu } from '@/composables/useContextMenu';
import { useExplorerTree } from '@/composables/useExplorerTree';
import { openMonitor, useObjectTabs } from '@/composables/useObjectTabs';
import { useQueryTabs } from '@/composables/useQueryTabs';
import { explorerApi } from '@/services/explorer';
import { objectApi } from '@/services/objects';
import { ApiError } from '@/services/http';
import { useConnectionsStore } from '@/stores/connections';
import { useBackupsStore } from '@/stores/backups';
import { useExportsStore } from '@/stores/exports';
import { useImportsStore } from '@/stores/imports';
import { useLayoutStore } from '@/stores/layout';
import { useMessagesStore } from '@/stores/messages';
import { useWorkspaceStore } from '@/stores/workspace';
import type { ConnectionProfile, DatabaseEngine, EngineFeature } from '@/types';
import type { ExplorerLocation, ExplorerNode, SearchHit } from '@/types/explorer';
import type { MenuEntry } from '@/types/menu';
import type { MaintenanceAction, ObjectAction, ObjectEditorInfo, ObjectLocation } from '@/types/objects';
import type { TableActionKind } from '@/types/schema';
import { BACKUP_HINT, backupHint } from '@/utils/backups';
import { closedFeatureHint } from '@/utils/engines';
import { monitorHint } from '@/utils/monitor';
import {
    connectionNodeId,
    databaseNodes,
    groupNodes,
    groupSource,
    objectNodes,
    routineNodes,
    schemaNodes,
    groupNode,
    triggerNodes,
} from '@/utils/explorerNodes';
import { exportMenuEntries } from '@/utils/exportMenus';
import { importMenuEntries } from '@/utils/importMenus';
import { objectMenuEntries } from '@/utils/objectMenus';

const props = defineProps<{
    connections: ConnectionProfile[];
    engines: DatabaseEngine[];
}>();

const page = usePage();
const layout = useLayoutStore();
const messages = useMessagesStore();
const store = useConnectionsStore();
const exports = useExportsStore();
const imports = useImportsStore();
const backups = useBackupsStore();
const workspace = useWorkspaceStore();
const contextMenu = useContextMenu();
const { commands, item } = useAppCommands();
const { openStructure, openData, openObject, openNewTable, openDefinition, openNewObject } = useObjectTabs();
const { openQuery } = useQueryTabs();

const canManage = computed(() => page.props.auth.permissions.includes('connections.manage'));
/** Phase 9A: a permission on a connection (its share), else the account's until it is known. */
const canOn = (connectionId: number | undefined, permission: string): boolean =>
    profileCan(connectionId === undefined ? undefined : store.byId(connectionId), page.props.auth.permissions, permission);
const permissionsOn = (connectionId: number | undefined): string[] => {
    const profile = connectionId === undefined ? undefined : store.byId(connectionId);

    return Array.isArray(profile?.permissions) ? profile.permissions : page.props.auth.permissions;
};
const schemaHint = (node: ExplorerNode): string | undefined =>
    canOn(node.location?.connectionId, 'schema.modify') ? undefined : 'Requires the “Modify schemas” permission';

/** The table rename / truncate / drop dialog, when open. */
const tableAction = ref<{ action: TableActionKind; engine: string; location: { connectionId: number; database: string; schema: string | null; table: string } } | null>(
    null,
);

/** Object rename / drop / enable / disable / refresh, and table maintenance dialogs, when open. */
const objectAction = ref<{ action: ObjectAction; location: ObjectLocation } | null>(null);
const maintenanceAction = ref<{ action: MaintenanceAction; location: { connectionId: number; database: string; schema: string | null; table: string } } | null>(null);

/**
 * Each connection's object editor info (what it can create, rename, toggle, maintain),
 * fetched the first time a node's menu needs it ('failed': not offered until the
 * connection changes state). Cleared when connections change state.
 */
const editorInfos = ref(new Map<number, ObjectEditorInfo | 'loading' | 'failed'>());
/** The node whose context menu is open, to fill in object entries once the info arrives. */
let menuNode: ExplorerNode | null = null;

watch(
    () => props.connections.map((profile) => `${profile.id}:${profile.state.status}`).join(),
    () => (editorInfos.value = new Map()),
);

function editorInfo(node: ExplorerNode): ObjectEditorInfo | 'loading' | null {
    const location = node.location;
    const profile = ownerOf(node);

    if (!location?.database || !profile || profile.state.status !== 'connected') {
        return null;
    }

    const cached = editorInfos.value.get(profile.id);

    if (cached !== undefined) {
        return cached === 'failed' ? null : cached;
    }

    editorInfos.value.set(profile.id, 'loading');
    objectApi
        .definition({ connectionId: profile.id, database: location.database, schema: location.schema ?? null, kind: 'view', name: null, table: null, lookupName: null })
        .then((read) => editorInfos.value.set(profile.id, read.info))
        .catch(() => editorInfos.value.set(profile.id, 'failed'))
        .finally(() => {
            if (contextMenu.state.open && menuNode === node) {
                contextMenu.state.items = nodeMenu(node);
            }
        });

    return 'loading';
}

/** Why a feature is not offered on this node's engine (Oracle: core only), or null. */
function closedHint(node: ExplorerNode, feature: EngineFeature): string | null {
    return closedFeatureHint(ownerOf(node)?.type, feature, props.engines);
}

function objectItems(node: ExplorerNode): MenuEntry[] {
    const profile = ownerOf(node);

    if (closedHint(node, 'objectEditor') !== null) {
        return [];
    }
    const entries = objectMenuEntries(node, {
        info: editorInfo(node),
        supportsSchemas: profile?.supportsSchemas ?? false,
        canModify: canOn(profile?.id, 'schema.modify'),
        canExecute: canOn(profile?.id, 'sql.execute'),
        newObject: openNewObject,
        openEditor: (target) => target.location && openDefinition(target.location),
        objectAction: (action, location) => (objectAction.value = { action, location }),
        maintenance: (action, location) => (maintenanceAction.value = { action, location }),
    });

    return entries.length > 0 ? [{ type: 'separator' }, ...entries] : [];
}

function tableActionItems(node: ExplorerNode): MenuEntry[] {
    const location = node.location;
    const profile = ownerOf(node);

    if (!location?.database || !location.object || !profile) {
        return [];
    }

    const target = { connectionId: location.connectionId, database: location.database, schema: location.schema ?? null, table: location.object };
    const open = (action: TableActionKind) => (tableAction.value = { action, engine: profile.type, location: target });
    const unavailable = closedHint(node, 'designer') ?? schemaHint(node);

    return [
        { type: 'separator' },
        { type: 'item', id: 'table-rename', label: 'Rename…', icon: TextCursorInput, unavailable, action: () => open('rename') },
        { type: 'item', id: 'table-truncate', label: 'Truncate…', icon: Eraser, danger: true, unavailable, action: () => open('truncate') },
        { type: 'item', id: 'table-drop', label: 'Drop…', icon: Trash2, danger: true, unavailable, action: () => open('drop') },
    ];
}

/** "New Table…" on a database (engines without schemas) or a schema. */
function newTableItems(node: ExplorerNode): MenuEntry[] {
    const location = node.location;
    const profile = ownerOf(node);

    if (!location?.database || !profile || (profile.supportsSchemas ? node.kind !== 'schema' : node.kind !== 'database')) {
        return [];
    }

    return [
        {
            type: 'item',
            id: 'node-new-table',
            label: 'New Table…',
            icon: SquarePlus,
            unavailable: closedHint(node, 'designer') ?? schemaHint(node),
            action: () => openNewTable({ connectionId: location.connectionId, database: location.database!, schema: location.schema ?? null }),
        },
    ];
}

function exportItems(node: ExplorerNode): MenuEntry[] {
    if (closedHint(node, 'export') !== null) {
        return [];
    }

    return exportMenuEntries(node, {
        supportsSchemas: ownerOf(node)?.supportsSchemas ?? false,
        canExport: canOn(ownerOf(node)?.id, 'data.export'),
        open: exports.openDialog,
    });
}

function importItems(node: ExplorerNode): MenuEntry[] {
    if (closedHint(node, 'import') !== null) {
        return [];
    }

    return importMenuEntries(node, {
        supportsSchemas: ownerOf(node)?.supportsSchemas ?? false,
        permissions: permissionsOn(ownerOf(node)?.id),
        open: imports.openWizard,
    });
}

/** Phase 9B: "Backup…", a schedule and the Backups tab, on a database (or schema) node. */
function backupItems(node: ExplorerNode): MenuEntry[] {
    const location = node.location;
    const profile = ownerOf(node);

    if ((node.kind !== 'database' && node.kind !== 'schema') || !location?.database || !profile) {
        return [];
    }

    const target = { connectionId: profile.id, database: location.database, schema: profile.supportsSchemas ? (location.schema ?? null) : null };
    const unavailable = !canOn(profile.id, 'database.backup')
        ? page.props.auth.permissions.includes('database.backup')
            ? 'Only the connection’s owner may back it up'
            : BACKUP_HINT
        : (backupHint(profile.type, props.engines) ?? undefined);
    const canSee = page.props.auth.permissions.includes('database.backup') || page.props.auth.permissions.includes('database.restore');

    return [
        { type: 'separator' },
        { type: 'item', id: 'node-backup', label: 'Backup…', icon: HardDrive, unavailable, action: () => backups.openDialog(target) },
        { type: 'item', id: 'node-backup-schedule', label: 'Backup Schedule…', icon: CalendarClock, unavailable, action: () => backups.openSchedule({ ...target, schedule: null }) },
        {
            type: 'item',
            id: 'node-backups',
            label: 'Backups',
            icon: ArchiveRestore,
            unavailable: canSee ? undefined : BACKUP_HINT,
            action: () => workspace.open('backups'),
        },
    ];
}

/** "New Query" on a node: a query tab on its connection, in its database. */
function newQueryItem(location: ExplorerLocation): MenuEntry {
    return {
        type: 'item',
        id: 'node-new-query',
        label: 'New Query',
        icon: SquareTerminal,
        unavailable: canOn(location.connectionId, 'sql.execute') ? undefined : 'Requires the “Execute SQL” permission',
        action: () => openQuery({ connectionId: location.connectionId, database: location.database ?? null }),
    };
}

const searchInput = ref<HTMLInputElement | null>(null);
const selectedId = ref<string | null>(null);
const selectedNode = computed<ExplorerNode | null>({ get: () => layout.explorerSelection, set: (node) => (layout.explorerSelection = node) });
const refreshing = ref(false);

watch(
    () => props.connections,
    (connections) => store.hydrate(connections),
    { immediate: true },
);

const nodeId = (profile: ConnectionProfile): string => connectionNodeId(profile.id);
const profileOf = (node: ExplorerNode): ConnectionProfile | undefined =>
    node.kind === 'connection' ? store.byId(Number(node.id.slice('conn:'.length))) : undefined;
/** The connection any node belongs to. */
const ownerOf = (node: ExplorerNode): ConnectionProfile | undefined =>
    profileOf(node) ?? (node.location ? store.byId(node.location.connectionId) : undefined);

function describe(profile: ConnectionProfile): string {
    const target = profile.filePath ?? `${profile.host}:${profile.effectivePort ?? ''}${profile.database ? `/${profile.database}` : ''}`;
    const status = profile.state.status === 'connected'
        ? `Connected${profile.state.serverVersion ? ` — ${profile.state.serverVersion}` : ''}`
        : profile.lastError
          ? `Last error: ${profile.lastError.message ?? profile.lastError.code}`
          : 'Not connected';

    const shared = isShared(profile) ? `\n${sharedDetail(profile)}` : '';

    return `${profile.engineLabel} · ${target}\n${status}${shared}`;
}

const roots = computed<ExplorerNode[]>(() =>
    sortWithSharedLast(store.sorted).map((profile) => ({
        id: nodeId(profile),
        label: profile.name,
        kind: 'connection',
        expandable: true,
        engine: profile.type,
        color: profile.color,
        location: { connectionId: profile.id },
        detail: sharedDetail(profile),
        shared: isShared(profile),
        title: describe(profile),
        status: store.busy[profile.id]
            ? 'busy'
            : profile.state.status === 'connected'
              ? 'connected'
              : profile.lastError
                ? 'error'
                : 'disconnected',
    })),
);

/**
 * Lazily loads one level of the tree from the explorer API (CLAUDE.md §5):
 * connection → databases → schemas (engines with schemas) → object groups → objects.
 * Expanding a disconnected connection connects to it first (real server round-trip).
 */
async function loadChildren(node: ExplorerNode): Promise<ExplorerNode[]> {
    const profile = ownerOf(node);
    const location = node.location;

    if (!profile || !location) {
        return [];
    }

    try {
        switch (node.kind) {
            case 'connection':
                if (profile.state.status !== 'connected' && !(await store.connect(profile.id))) {
                    throw new Error(store.byId(profile.id)?.lastError?.message ?? 'Could not connect.');
                }

                return databaseNodes(profile, await explorerApi.databases(profile.id));
            case 'database':
                return profile.supportsSchemas
                    ? schemaNodes(node, await explorerApi.schemas(profile.id, location.database!))
                    : groupNodes(node, profile);
            case 'schema':
                return groupNodes(node, profile);
            case 'object-group':
                switch (groupSource(location.group!)) {
                    case 'routines':
                        return routineNodes(node, await explorerApi.routines(profile.id, location.database!, location.schema ?? null));
                    case 'triggers':
                        return triggerNodes(node, await explorerApi.triggers(profile.id, location.database!, location.schema ?? null));
                    default:
                        return objectNodes(node, await explorerApi.objects(profile.id, location.database!, location.schema ?? null));
                }
            default:
                return [];
        }
    } catch (error) {
        if (error instanceof ApiError && error.code === 'not_connected') {
            // The session expired or was closed in another tab: show the real state.
            await store.refreshOne(profile.id);
        }

        throw error;
    }
}

const tree = useExplorerTree(toRef(() => roots.value), loadChildren);

// Disconnecting (or an expired session) drops the loaded branch: re-expanding
// connects again and reloads instead of showing stale objects.
watch(
    () => store.items.map((profile) => [profile.id, profile.state.status] as const),
    (states) => {
        for (const [id, status] of states) {
            if (status !== 'connected' && tree.isLoaded(connectionNodeId(id))) {
                tree.reset(connectionNodeId(id));
            }
        }
    },
);

/**
 * Refresh a node: clear the server's metadata cache for its connection, then reload the
 * node's children (every level below is fetched again when expanded).
 */
async function refreshNode(node: ExplorerNode): Promise<void> {
    const profile = ownerOf(node);

    if (!profile) {
        return;
    }

    try {
        if (profile.state.status === 'connected') {
            await explorerApi.refresh(profile.id);
        }
    } catch (error) {
        messages.push('error', `${profile.name}: ${error instanceof Error ? error.message : 'Could not refresh.'}`);

        return;
    }

    await tree.refresh(node);
}

// An object was created, renamed or dropped (designer, object editor, actions): reload
// that database's (or schema's) list of its kind, with the server's metadata cache cleared.
watch(
    () => layout.explorerReloadRequest,
    (request) => {
        if (request) {
            void refreshNode(groupNode(request.connectionId, request.database, request.schema, request.group));
        }
    },
);

async function copyName(node: ExplorerNode): Promise<void> {
    try {
        await navigator.clipboard.writeText(node.label);
        messages.push('info', `Copied “${node.label}”.`);
    } catch {
        messages.push('error', 'The browser did not allow copying to the clipboard.');
    }
}

watch(
    () => layout.explorerSearchFocusRequest,
    async () => {
        await nextTick();
        searchInput.value?.focus();
        searchInput.value?.select();
    },
);

async function refresh(): Promise<void> {
    refreshing.value = true;

    try {
        await store.refresh();
        messages.push('info', 'Connections refreshed.');
    } catch {
        messages.push('error', 'Could not refresh the connections.');
    } finally {
        refreshing.value = false;
    }
}

/** Phase 9A: the connection whose share dialog is open. */
const sharing = ref<ConnectionProfile | null>(null);

function connectionMenu(profile: ConnectionProfile): MenuEntry[] {
    const busy = store.busy[profile.id] !== undefined;
    const connected = profile.state.status === 'connected';
    const manageHint = canManage.value ? undefined : 'Requires the “Manage connections” permission';

    return [
        newQueryItem({ connectionId: profile.id }),
        { type: 'separator' },
        ...(connected
            ? [
                  { type: 'item', id: 'conn-refresh', label: 'Refresh', icon: RefreshCw, disabled: busy, action: () => void refreshNode(rootNode(profile)) } as MenuEntry,
                  { type: 'separator' } as MenuEntry,
              ]
            : []),
        connected
            ? { type: 'item', id: 'conn-disconnect', label: 'Disconnect', icon: Unplug, disabled: busy, action: () => void store.disconnect(profile.id) }
            : { type: 'item', id: 'conn-connect', label: 'Connect', icon: Plug, disabled: busy, action: () => void store.connect(profile.id) },
        { type: 'item', id: 'conn-reconnect', label: 'Reconnect', icon: RotateCw, disabled: busy, action: () => void store.reconnect(profile.id) },
        { type: 'item', id: 'conn-test', label: 'Test Connection', icon: PlugZap, disabled: busy, action: () => void store.test(profile.id) },
        // Phase 9C: a closed connection is opened from the tab.
        { type: 'item', id: 'conn-monitor', label: 'Server Monitor…', icon: Activity, unavailable: monitorHint(profile, props.engines, page.props.auth?.permissions ?? []), action: () => openMonitor(profile) },
        // Phase 9A: only the owner edits, copies, shares or deletes a connection.
        ...(isShared(profile)
            ? []
            : ([
                  { type: 'separator' },
                  { type: 'item', id: 'conn-edit', label: 'Edit Connection…', icon: Pencil, unavailable: manageHint, disabled: busy, action: () => store.openEdit(profile.id) },
                  { type: 'item', id: 'conn-duplicate', label: 'Duplicate', icon: CopyPlus, unavailable: manageHint, disabled: busy, action: () => void store.duplicate(profile.id) },
                  { type: 'item', id: 'conn-share', label: 'Share…', icon: Share2, unavailable: manageHint, disabled: busy, action: () => (sharing.value = profile) },
                  { type: 'item', id: 'conn-delete', label: 'Delete', icon: Trash2, danger: true, unavailable: manageHint, disabled: busy, action: () => (store.pendingDelete = profile) },
              ] as MenuEntry[])),
    ];
}

function rootNode(profile: ConnectionProfile): ExplorerNode {
    return roots.value.find((node) => node.id === nodeId(profile))!;
}

function onTreeContextMenu(event: MouseEvent, node: ExplorerNode): void {
    menuNode = node;
    contextMenu.show(event, nodeMenu(node));
}

function nodeMenu(node: ExplorerNode): MenuEntry[] {
    const profile = profileOf(node);

    if (profile) {
        return connectionMenu(profile);
    }

    if (node.kind === 'table' || node.kind === 'view') {
        const location = node.location;

        return [
            { type: 'item', id: 'object-data', label: node.kind === 'view' ? 'Open View' : 'Open Table', icon: Table2, disabled: !location, action: () => location && openData(location) },
            { type: 'item', id: 'object-structure', label: 'Open Structure', icon: FileSearch, disabled: !location, action: () => location && openStructure(location) },
            ...(node.location ? [newQueryItem(node.location)] : []),
            ...exportItems(node),
            ...importItems(node),
            { type: 'item', id: 'object-copy', label: 'Copy Name', icon: Copy, action: () => void copyName(node) },
            ...(node.kind === 'table' ? tableActionItems(node) : []),
            ...objectItems(node),
        ];
    }

    if (node.kind === 'procedure' || node.kind === 'function' || node.kind === 'trigger') {
        const location = node.location;

        return [
            { type: 'item', id: 'object-definition', label: 'Open Definition', icon: FileCode2, action: () => onOpen(node) },
            ...(node.kind === 'trigger' && location?.table
                ? [
                      {
                          type: 'item',
                          id: 'object-table',
                          label: `Open Table “${location.table}”`,
                          icon: Table2,
                          action: () => openData({ ...location, object: location.table, objectKind: 'table' }),
                      } as MenuEntry,
                  ]
                : []),
            { type: 'item', id: 'object-copy', label: 'Copy Name', icon: Copy, action: () => void copyName(node) },
            ...objectItems(node),
        ];
    }

    return [
        { type: 'item', id: 'node-refresh', label: 'Refresh', icon: RefreshCw, action: () => void refreshNode(node) },
        ...(node.kind === 'database' || node.kind === 'schema'
            ? [
                  { type: 'item', id: 'node-search', label: 'Search Objects…', icon: TextSearch, action: () => void searchIn(node) } as MenuEntry,
                  ...(node.location ? [newQueryItem(node.location)] : []),
                  ...newTableItems(node),
              ]
            : []),
        ...exportItems(node),
        ...importItems(node),
        ...backupItems(node),
        ...(node.kind === 'object-group'
            ? []
            : [{ type: 'item', id: 'node-copy', label: 'Copy Name', icon: Copy, action: () => void copyName(node) } as MenuEntry]),
        ...objectItems(node),
    ];
}

function onBackgroundContextMenu(event: MouseEvent): void {
    if (event.defaultPrevented) {
        return;
    }

    contextMenu.show(event, [
        item(commands.newConnection),
        { type: 'separator' },
        { type: 'item', id: 'explorer-refresh', label: 'Refresh', icon: RefreshCw, action: () => void refresh() },
        { type: 'item', id: 'explorer-collapse', label: 'Collapse All', icon: ListCollapse, action: tree.collapseAll },
    ]);
}

function onOpen(node: ExplorerNode): void {
    if (node.expandable) {
        void tree.toggle(node);
    } else if (node.location?.object !== undefined) {
        openObject(node.location);
    }
}

function onSelect(node: ExplorerNode): void {
    selectedId.value = node.id;
    selectedNode.value = node;
}

/* ----- Server-side object search (one database, every schema and object kind) ----- */

interface SearchScope {
    connectionId: number;
    database: string;
    label: string;
}

/** The database of the selected node, if its connection is open. */
const searchScope = computed<SearchScope | null>(() => {
    const location = selectedNode.value?.location;
    const profile = location ? store.byId(location.connectionId) : undefined;

    if (!location?.database || !profile || profile.state.status !== 'connected') {
        return null;
    }

    return { connectionId: location.connectionId, database: location.database, label: `${profile.name} › ${location.database}` };
});

const serverSearch = ref<{
    scope: SearchScope;
    query: string;
    hits: SearchHit[];
    truncated: boolean;
    loading: boolean;
    error: string | null;
} | null>(null);

let searchSequence = 0;

async function runServerSearch(): Promise<void> {
    const scope = searchScope.value;
    const query = tree.query.value.trim();

    if (!scope || query === '') {
        return;
    }

    const sequence = ++searchSequence;
    serverSearch.value = { scope, query, hits: [], truncated: false, loading: true, error: null };

    try {
        const result = await explorerApi.search(scope.connectionId, scope.database, query);

        if (sequence === searchSequence) {
            serverSearch.value = { scope, query, hits: result.results, truncated: result.truncated, loading: false, error: null };
        }
    } catch (error) {
        if (sequence !== searchSequence) {
            return;
        }

        serverSearch.value = { scope, query, hits: [], truncated: false, loading: false, error: error instanceof Error ? error.message : 'Search failed.' };

        if (error instanceof ApiError && error.code === 'not_connected') {
            await store.refreshOne(scope.connectionId);
        }
    }
}

function closeServerSearch(): void {
    searchSequence++;
    serverSearch.value = null;
}

// A different query (or clearing it) drops results that no longer match the box.
watch(
    () => tree.query.value.trim(),
    (query) => {
        if (serverSearch.value && serverSearch.value.query !== query) {
            closeServerSearch();
        }
    },
);

// Results of a connection that was closed would only lead to "not connected" errors.
watch(
    () => (serverSearch.value ? store.byId(serverSearch.value.scope.connectionId)?.state.status : undefined),
    (status) => {
        if (serverSearch.value && status !== 'connected') {
            closeServerSearch();
        }
    },
);

/** Context menu "Search Objects…": scope the search to this database and focus the box. */
async function searchIn(node: ExplorerNode): Promise<void> {
    onSelect(node);
    await nextTick();
    searchInput.value?.focus();
    searchInput.value?.select();

    if (tree.query.value.trim() !== '') {
        await runServerSearch();
    }
}

function openHit(hit: SearchHit): void {
    const scope = serverSearch.value?.scope;

    if (!scope) {
        return;
    }

    const location: ExplorerLocation = {
        connectionId: scope.connectionId,
        database: scope.database,
        schema: hit.schema,
        object: hit.name,
        objectKind: hit.type,
        specificName: hit.specificName ?? undefined,
        arguments: hit.type === 'procedure' || hit.type === 'function' ? hit.detail : null,
        table: hit.table ?? undefined,
    };

    openObject(location);
}
</script>

<template>
    <aside class="flex h-full min-h-0 flex-col bg-surface" aria-label="Database explorer">
        <div class="flex h-7 shrink-0 items-center gap-0.5 border-b border-line bg-surface-2 pr-1 pl-2">
            <span class="text-[11px] font-semibold tracking-wide text-fg-muted uppercase">Connections</span>
            <div class="ml-auto flex items-center">
                <button
                    type="button"
                    class="grid size-6 place-items-center rounded text-fg-muted hover:bg-hover hover:text-fg disabled:cursor-not-allowed disabled:opacity-40"
                    :disabled="!canManage"
                    :title="canManage ? 'New Connection' : `New Connection — ${commands.newConnection.unavailable}`"
                    aria-label="New connection"
                    data-testid="new-connection"
                    @click="store.openCreate()"
                >
                    <Plus class="size-3.5" />
                </button>
                <button
                    type="button"
                    class="grid size-6 place-items-center rounded text-fg-muted hover:bg-hover hover:text-fg"
                    title="Refresh"
                    aria-label="Refresh explorer"
                    :disabled="refreshing"
                    @click="refresh"
                >
                    <RefreshCw class="size-3.5" :class="refreshing ? 'animate-spin' : ''" />
                </button>
                <button
                    type="button"
                    class="grid size-6 place-items-center rounded text-fg-muted hover:bg-hover hover:text-fg"
                    title="Collapse all"
                    aria-label="Collapse all"
                    @click="tree.collapseAll()"
                >
                    <ListCollapse class="size-3.5" />
                </button>
            </div>
        </div>

        <div class="shrink-0 border-b border-line p-1.5">
            <label class="relative block">
                <span class="sr-only">Search loaded objects</span>
                <Search class="pointer-events-none absolute top-1/2 left-2 size-3.5 -translate-y-1/2 text-fg-subtle" />
                <input
                    ref="searchInput"
                    v-model="tree.query.value"
                    type="search"
                    placeholder="Search objects  ( / )"
                    class="h-6 w-full rounded border border-line bg-surface-2 pr-6 pl-7 text-[12px] placeholder:text-fg-subtle focus:border-accent focus:outline-none [&::-webkit-search-cancel-button]:appearance-none"
                    @keydown.escape="tree.query.value = ''"
                    @keydown.enter.prevent="runServerSearch"
                />
                <button
                    v-if="tree.query.value"
                    type="button"
                    class="absolute top-1/2 right-1 grid size-4 -translate-y-1/2 place-items-center rounded text-fg-subtle hover:text-fg"
                    aria-label="Clear search"
                    @click="tree.query.value = ''"
                >
                    <X class="size-3" />
                </button>
            </label>
            <template v-if="tree.query.value.trim() && !serverSearch">
                <button
                    v-if="searchScope"
                    type="button"
                    class="mt-1 flex h-6 w-full items-center gap-1.5 rounded px-1.5 text-left text-[11.5px] text-fg-muted hover:bg-hover hover:text-fg"
                    data-testid="search-server"
                    @click="runServerSearch"
                >
                    <TextSearch class="size-3.5 shrink-0" />
                    <span class="truncate">Search all objects in {{ searchScope.database }}</span>
                    <kbd class="ml-auto shrink-0 text-[10.5px] opacity-70">Enter</kbd>
                </button>
                <p v-else class="mt-1 px-1.5 text-[11px] leading-snug text-fg-subtle">
                    Filtering loaded objects. Select a database of an open connection to search all of its objects.
                </p>
            </template>
        </div>

        <ExplorerSearchResults
            v-if="serverSearch"
            :scope="serverSearch.scope.label"
            :query="serverSearch.query"
            :hits="serverSearch.hits"
            :truncated="serverSearch.truncated"
            :loading="serverSearch.loading"
            :error="serverSearch.error"
            @open="openHit"
            @close="closeServerSearch"
        />

        <div class="flex min-h-0 flex-1 flex-col overflow-hidden" @contextmenu="onBackgroundContextMenu">
            <ExplorerTree
                v-if="tree.rows.value.length > 0"
                class="min-h-0 flex-1"
                :rows="tree.rows.value"
                :selected-id="selectedId"
                @select="onSelect"
                @toggle="tree.toggle($event)"
                @expand="tree.expand($event)"
                @collapse="tree.collapse($event)"
                @open="onOpen"
                @contextmenu="(event, node) => (event.preventDefault(), onTreeContextMenu(event, node))"
            />

            <p v-else-if="tree.query.value && store.items.length > 0" class="px-3 py-4 text-center text-[12px] text-fg-subtle">
                No loaded objects match “{{ tree.query.value }}”.
            </p>

            <div v-else class="flex flex-col items-center gap-2 px-4 py-8 text-center" data-testid="explorer-empty">
                <Cable class="size-8 text-fg-subtle" :stroke-width="1.25" />
                <p class="text-[12.5px] font-medium">No connections yet</p>
                <p v-if="canManage" class="text-[12px] leading-relaxed text-fg-muted">
                    Add a MySQL, MariaDB, PostgreSQL or SQLite connection to get started.
                </p>
                <p v-else class="text-[12px] leading-relaxed text-fg-muted">
                    Your role cannot create connections. Ask an administrator for access.
                </p>
                <button
                    v-if="canManage"
                    type="button"
                    class="mt-1 flex h-7 items-center gap-1.5 rounded bg-accent px-3 text-[12px] font-medium text-accent-fg hover:opacity-90"
                    @click="store.openCreate()"
                >
                    <Plus class="size-3.5" /> New Connection
                </button>
            </div>
        </div>

        <EngineStatusList :engines="engines" />

        <ConnectionDialog :engines="engines" />
        <ConfirmDeleteConnectionDialog />
        <ShareConnectionDialog v-if="sharing" :connection="sharing" @close="sharing = null" />
        <TableActionDialog
            v-if="tableAction"
            :action="tableAction.action"
            :engine="tableAction.engine"
            :location="tableAction.location"
            @close="tableAction = null"
        />
        <ObjectActionDialog v-if="objectAction" :action="objectAction.action" :location="objectAction.location" @close="objectAction = null" />
        <MaintenanceDialog v-if="maintenanceAction" :action="maintenanceAction.action" :location="maintenanceAction.location" @close="maintenanceAction = null" />
    </aside>
</template>
