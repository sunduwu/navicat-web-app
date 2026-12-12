import { Activity, Brush, FileCode2, FilePlus2, Power, PowerOff, RefreshCcw, TextCursorInput, Trash2, Wrench } from 'lucide-vue-next';
import type { NewObjectTabParams } from '@/composables/useObjectTabs';
import type { ExplorerNode } from '@/types/explorer';
import type { MenuEntry } from '@/types/menu';
import { isObjectKind, type MaintenanceAction, type ObjectAction, type ObjectEditorInfo, type ObjectKind, type ObjectLocation } from '@/types/objects';

/**
 * The explorer's object editor entries (Phase 6B) for a node: new views, routines and
 * triggers, object actions and table maintenance. Only what the engine's editor info
 * offers is listed; changes without schema.modify are shown disabled with the hint.
 */
export interface ObjectMenuContext {
    /** The connection's object editor info; 'loading' while it is fetched; null if unavailable. */
    info: ObjectEditorInfo | 'loading' | null;
    /** Objects live in schemas (PostgreSQL): "New …" goes on schema nodes, else on database nodes. */
    supportsSchemas: boolean;
    canModify: boolean;
    canExecute: boolean;
    newObject: (location: NewObjectTabParams) => void;
    openEditor: (node: ExplorerNode) => void;
    objectAction: (action: ObjectAction, location: ObjectLocation) => void;
    maintenance: (action: MaintenanceAction, table: { connectionId: number; database: string; schema: string | null; table: string }) => void;
}

const MODIFY_HINT = 'Requires the “Modify schemas” permission';
const EXECUTE_HINT = 'Requires the “Execute SQL” permission';

const NEW_LABELS: Record<ObjectKind, string> = {
    view: 'New View…',
    materialized_view: 'New Materialized View…',
    procedure: 'New Procedure…',
    function: 'New Function…',
    trigger: 'New Trigger…',
};

const MAINTENANCE: Record<MaintenanceAction, { label: string; icon: typeof Activity }> = {
    analyze: { label: 'Analyze…', icon: Activity },
    optimize: { label: 'Optimize…', icon: Wrench },
    vacuum: { label: 'Vacuum…', icon: Brush },
};

/** The object editor location of an object node. */
export function nodeObjectLocation(node: ExplorerNode): ObjectLocation | null {
    const location = node.location;
    const kind = location?.objectKind;

    if (!location?.database || location.object === undefined || !isObjectKind(kind)) {
        return null;
    }

    const routine = kind === 'procedure' || kind === 'function';

    return {
        connectionId: location.connectionId,
        database: location.database,
        schema: location.schema ?? null,
        kind,
        name: location.object,
        table: kind === 'trigger' ? (location.table ?? null) : null,
        lookupName: routine ? (location.specificName ?? location.object) : location.object,
    };
}

export function objectMenuEntries(node: ExplorerNode, context: ObjectMenuContext): MenuEntry[] {
    const location = node.location;

    if (!location?.database) {
        return [];
    }

    if (context.info === 'loading') {
        return [{ type: 'item', id: 'object-actions-loading', label: 'Loading object actions…', disabled: true }];
    }

    const info = context.info;

    if (info === null) {
        return [];
    }

    const database = location.database;
    const schema = location.schema ?? null;
    const modify = context.canModify ? undefined : MODIFY_HINT;
    const newItem = (kind: ObjectKind, table: string | null = null): MenuEntry => ({
        type: 'item',
        id: `object-new-${kind}`,
        label: NEW_LABELS[kind],
        icon: FilePlus2,
        unavailable: modify,
        action: () => context.newObject({ connectionId: location.connectionId, database, schema, kind, table }),
    });

    // Where objects live: a schema (PostgreSQL) or a database.
    if (node.kind === (context.supportsSchemas ? 'schema' : 'database')) {
        return (['view', 'materialized_view', 'procedure', 'function'] as const).filter((kind) => info.kinds.includes(kind)).map((kind) => newItem(kind));
    }

    if (node.kind === 'object-group') {
        const group = location.group;

        return isObjectKind(group) && info.kinds.includes(group) ? [newItem(group)] : [];
    }

    if (node.kind === 'table' && location.object !== undefined) {
        const table = { connectionId: location.connectionId, database, schema, table: location.object };

        return [
            ...(info.kinds.includes('trigger') ? [newItem('trigger', location.object)] : []),
            ...info.maintenance.map(
                (action): MenuEntry => ({
                    type: 'item',
                    id: `table-${action}`,
                    label: MAINTENANCE[action].label,
                    icon: MAINTENANCE[action].icon,
                    unavailable: modify,
                    action: () => context.maintenance(action, table),
                }),
            ),
        ];
    }

    const object = nodeObjectLocation(node);

    if (object === null || !info.kinds.includes(object.kind)) {
        return [];
    }

    const act = (action: ObjectAction, label: string, icon: typeof Activity, extra: { danger?: boolean; unavailable?: string } = {}): MenuEntry => ({
        type: 'item',
        id: `object-${action}`,
        label,
        icon,
        unavailable: modify,
        ...extra,
        action: () => context.objectAction(action, object),
    });
    const entries: MenuEntry[] = [];

    if (object.kind === 'view' || object.kind === 'materialized_view') {
        entries.push({ type: 'item', id: 'object-edit', label: 'Edit Definition', icon: FileCode2, action: () => context.openEditor(node) });
    }

    if (info.rename.includes(object.kind)) {
        entries.push(act('rename', 'Rename…', TextCursorInput));
    }

    entries.push(act('drop', 'Drop…', Trash2, { danger: true }));

    if (object.kind === 'materialized_view') {
        entries.push(act('refresh', 'Refresh', RefreshCcw, { unavailable: modify ?? (context.canExecute ? undefined : EXECUTE_HINT) }));
    }

    if (object.kind === 'trigger' && info.triggerToggle && location.enabled !== undefined) {
        entries.push(location.enabled ? act('disable', 'Disable', PowerOff) : act('enable', 'Enable', Power));
    }

    return entries;
}
