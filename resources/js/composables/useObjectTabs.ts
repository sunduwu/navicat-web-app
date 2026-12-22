import { useWorkspaceStore } from '@/stores/workspace';
import type { ExplorerLocation, MetadataObjectKind } from '@/types/explorer';
import { isObjectKind, type ObjectKind, type ObjectLocation } from '@/types/objects';
import { qualifiedName } from '@/utils/explorerNodes';

/** One server monitor tab for each connection (Phase 9C). */
export function openMonitor(profile: { id: number; name: string }): void {
    useWorkspaceStore().open('monitor', { key: String(profile.id), title: `Monitor: ${profile.name}`, params: { connectionId: profile.id } });
}

type TabParams = Record<string, string | number | boolean | null>;

export interface StructureTabParams {
    connectionId: number;
    database: string;
    schema: string | null;
    table: string;
    objectKind: MetadataObjectKind | null;
}

/** Reads a structure tab's params back from the (persisted, untyped) tab params. */
export function structureParams(params: TabParams): StructureTabParams | null {
    const { connectionId, database, schema, table, objectKind } = params;

    if (typeof connectionId !== 'number' || typeof database !== 'string' || typeof table !== 'string') {
        return null;
    }

    return {
        connectionId,
        database,
        schema: typeof schema === 'string' ? schema : null,
        table,
        objectKind: objectKind === 'table' || objectKind === 'view' || objectKind === 'materialized_view' ? objectKind : null,
    };
}

/** A data tab shows the rows of the same objects as a structure tab. */
export type DataTabParams = StructureTabParams;

/** Reads a data tab's params back from the (persisted, untyped) tab params. */
export function dataParams(params: TabParams): DataTabParams | null {
    return structureParams(params);
}

export interface DefinitionTabParams {
    connectionId: number;
    database: string;
    schema: string | null;
    objectType: ObjectKind;
    /** Display name. */
    name: string;
    /** Routines: the overload's specificName; views and triggers: their name. */
    lookupName: string;
    /** Triggers: their table. */
    table: string | null;
    /** Routines: argument list, for the header. */
    arguments: string | null;
}


/** Reads a definition tab's params back from the (persisted, untyped) tab params. */
export function definitionParams(params: TabParams): DefinitionTabParams | null {
    const { connectionId, database, schema, objectType, name, lookupName, table } = params;

    if (
        typeof connectionId !== 'number' ||
        typeof database !== 'string' ||
        typeof name !== 'string' ||
        typeof lookupName !== 'string' ||
        !isObjectKind(objectType) ||
        (objectType === 'trigger' && typeof table !== 'string')
    ) {
        return null;
    }

    return {
        connectionId,
        database,
        schema: typeof schema === 'string' ? schema : null,
        objectType,
        name,
        lookupName,
        table: typeof table === 'string' ? table : null,
        arguments: typeof params.arguments === 'string' ? params.arguments : null,
    };
}

/** The object editor's location of a definition tab. */
export function definitionLocation(params: DefinitionTabParams): ObjectLocation {
    return {
        connectionId: params.connectionId,
        database: params.database,
        schema: params.schema,
        kind: params.objectType,
        name: params.name,
        table: params.table,
        lookupName: params.lookupName,
    };
}

export interface NewObjectTabParams {
    connectionId: number;
    database: string;
    schema: string | null;
    kind: ObjectKind;
    /** Triggers: the table they go on, when known. */
    table: string | null;
}

/** Reads a new-object tab's params back from the (persisted, untyped) tab params. */
export function newObjectParams(params: TabParams): NewObjectTabParams | null {
    const { connectionId, database, schema, kind, table } = params;

    if (typeof connectionId !== 'number' || typeof database !== 'string' || !isObjectKind(kind)) {
        return null;
    }

    return { connectionId, database, schema: typeof schema === 'string' ? schema : null, kind, table: typeof table === 'string' ? table : null };
}

export interface NewTableTabParams {
    connectionId: number;
    database: string;
    schema: string | null;
}

/** Reads a new-table tab's params back from the (persisted, untyped) tab params. */
export function newTableParams(params: TabParams): NewTableTabParams | null {
    const { connectionId, database, schema } = params;

    if (typeof connectionId !== 'number' || typeof database !== 'string') {
        return null;
    }

    return { connectionId, database, schema: typeof schema === 'string' ? schema : null };
}

let newTableSequence = 0;
let newObjectSequence = 0;

const KIND_LABELS: Record<ObjectKind, string> = {
    view: 'view',
    materialized_view: 'materialized view',
    procedure: 'procedure',
    function: 'function',
    trigger: 'trigger',
};

/**
 * Opens database objects in workspace tabs. One tab per object: opening it again
 * focuses the existing tab.
 */
export function useObjectTabs() {
    const workspace = useWorkspaceStore();

    function openStructure(location: ExplorerLocation): void {
        if (location.database === undefined || location.object === undefined) {
            return;
        }

        const params: StructureTabParams = {
            connectionId: location.connectionId,
            database: location.database,
            schema: location.schema ?? null,
            table: location.object,
            objectKind:
                location.objectKind === 'table' || location.objectKind === 'view' || location.objectKind === 'materialized_view'
                    ? location.objectKind
                    : null,
        };

        workspace.open('structure', {
            key: JSON.stringify([params.connectionId, params.database, params.schema, params.table]),
            title: qualifiedName(location) || location.object,
            params: { ...params },
        });
    }

    /** Tables and views: their rows. */
    function openData(location: ExplorerLocation): void {
        if (location.database === undefined || location.object === undefined) {
            return;
        }

        const params: DataTabParams = {
            connectionId: location.connectionId,
            database: location.database,
            schema: location.schema ?? null,
            table: location.object,
            objectKind:
                location.objectKind === 'table' || location.objectKind === 'view' || location.objectKind === 'materialized_view'
                    ? location.objectKind
                    : null,
        };

        workspace.open('data', {
            key: JSON.stringify([params.connectionId, params.database, params.schema, params.table]),
            title: qualifiedName(location) || location.object,
            params: { ...params },
        });
    }

    /** Views, materialized views, procedures, functions and triggers: the object editor. */
    function openDefinition(location: ExplorerLocation): void {
        const type = location.objectKind;

        if (location.database === undefined || location.object === undefined || !isObjectKind(type)) {
            return;
        }

        const lookupName = type === 'procedure' || type === 'function' ? location.specificName : location.object;

        if (lookupName === undefined || (type === 'trigger' && location.table === undefined)) {
            return;
        }

        const params: DefinitionTabParams = {
            connectionId: location.connectionId,
            database: location.database,
            schema: location.schema ?? null,
            objectType: type,
            name: location.object,
            lookupName,
            table: location.table ?? null,
            arguments: location.arguments ?? null,
        };

        workspace.open('definition', {
            key: JSON.stringify([params.connectionId, params.database, params.schema, type, params.table, lookupName]),
            title: type === 'procedure' || type === 'function' ? `${qualifiedName(location)}()` : qualifiedName(location),
            params: { ...params },
        });
    }

    /** Opens whatever the object's natural tab is. */
    function openObject(location: ExplorerLocation): void {
        if (location.objectKind === 'procedure' || location.objectKind === 'function' || location.objectKind === 'trigger') {
            openDefinition(location);
        } else {
            openData(location);
        }
    }

    /** The table designer for a new table in a database (and schema). Each call opens a new tab. */
    function openNewTable(location: NewTableTabParams): void {
        newTableSequence++;
        workspace.open('new-table', {
            key: JSON.stringify([location.connectionId, location.database, location.schema, Date.now(), newTableSequence]),
            title: `New table · ${location.schema ?? location.database}`,
            params: { ...location },
        });
    }

    /** The object editor for an object known by its editor location (after a save or rename). */
    function openObjectEditor(location: ObjectLocation, args: string | null = null): void {
        if (location.name === null) {
            return;
        }

        openDefinition({
            connectionId: location.connectionId,
            database: location.database,
            schema: location.schema,
            object: location.name,
            objectKind: location.kind,
            specificName: location.lookupName ?? location.name,
            arguments: args,
            table: location.table ?? undefined,
        });
    }

    /** The object editor for a new view, routine or trigger. Each call opens a new tab. */
    function openNewObject(location: NewObjectTabParams): void {
        newObjectSequence++;
        workspace.open('new-object', {
            key: JSON.stringify([location.connectionId, location.database, location.schema, location.kind, Date.now(), newObjectSequence]),
            title: `New ${KIND_LABELS[location.kind]} · ${location.table ?? location.schema ?? location.database}`,
            params: { ...location },
        });
    }

    return { openStructure, openData, openDefinition, openObject, openNewTable, openObjectEditor, openNewObject };
}
