import type { ConnectionProfile } from '@/types';
import type {
    DatabaseMeta,
    ExplorerLocation,
    ExplorerNode,
    ExplorerObjectType,
    ObjectMeta,
    RoutineMeta,
    SchemaMeta,
    TriggerMeta,
} from '@/types/explorer';

/**
 * Builds explorer tree nodes from explorer API metadata. Pure functions: no I/O.
 *
 * Node ids are hierarchical and percent-encode every name, so names containing "/",
 * ":" or spaces can never collide: conn:3/db:shop/sch:public/g:table/o:orders.
 */

export const GROUP_LABELS: Record<ExplorerObjectType, string> = {
    table: 'Tables',
    view: 'Views',
    materialized_view: 'Materialized Views',
    procedure: 'Procedures',
    function: 'Functions',
    trigger: 'Triggers',
};

/** Singular, for tooltips and tab headers. */
export const TYPE_LABELS: Record<ExplorerObjectType, string> = {
    table: 'Table',
    view: 'View',
    materialized_view: 'Materialized view',
    procedure: 'Procedure',
    function: 'Function',
    trigger: 'Trigger',
};

/** Which API list an object group is loaded from. */
export function groupSource(group: ExplorerObjectType): 'objects' | 'routines' | 'triggers' {
    switch (group) {
        case 'procedure':
        case 'function':
            return 'routines';
        case 'trigger':
            return 'triggers';
        default:
            return 'objects';
    }
}

const part = (prefix: string, name: string): string => `${prefix}:${encodeURIComponent(name)}`;

export const connectionNodeId = (connectionId: number): string => `conn:${connectionId}`;

/** Object groups the engine has, in display order (reported by the server). */
export function objectGroups(profile: Pick<ConnectionProfile, 'objectTypes'>): ExplorerObjectType[] {
    return profile.objectTypes;
}

export function databaseNodes(profile: ConnectionProfile, databases: DatabaseMeta[]): ExplorerNode[] {
    return databases.map((database) => ({
        id: `${connectionNodeId(profile.id)}/${part('db', database.name)}`,
        label: database.name,
        kind: 'database',
        expandable: true,
        muted: database.isSystem,
        detail: database.isSystem ? 'system' : undefined,
        title: [database.name, database.charset && `Charset: ${database.charset}`, database.collation && `Collation: ${database.collation}`]
            .filter(Boolean)
            .join('\n'),
        location: { connectionId: profile.id, database: database.name },
    }));
}

export function schemaNodes(parent: ExplorerNode, schemas: SchemaMeta[]): ExplorerNode[] {
    const location = parent.location!;

    return schemas.map((schema) => ({
        id: `${parent.id}/${part('sch', schema.name)}`,
        label: schema.name,
        kind: 'schema',
        expandable: true,
        muted: schema.isSystem,
        detail: schema.isSystem ? 'system' : undefined,
        title: schema.owner ? `${schema.name}\nOwner: ${schema.owner}` : schema.name,
        location: { connectionId: location.connectionId, database: location.database, schema: schema.name },
    }));
}

/** "Tables", "Views"… under a database (no schemas) or a schema. */
export function groupNodes(parent: ExplorerNode, profile: Pick<ConnectionProfile, 'objectTypes'>): ExplorerNode[] {
    const location = parent.location!;

    return objectGroups(profile).map((group) => ({
        id: `${parent.id}/g:${group}`,
        label: GROUP_LABELS[group],
        kind: 'object-group',
        expandable: true,
        location: { ...location, group },
    }));
}

/**
 * An object group node of a database (or of a schema), as the tree builds it: used to
 * reload a list after an object is created, renamed or dropped elsewhere.
 */
export function groupNode(connectionId: number, database: string, schema: string | null, group: ExplorerObjectType): ExplorerNode {
    const parentId = `${connectionNodeId(connectionId)}/${part('db', database)}${schema === null ? '' : `/${part('sch', schema)}`}`;

    return {
        id: `${parentId}/g:${group}`,
        label: GROUP_LABELS[group],
        kind: 'object-group',
        expandable: true,
        location: schema === null ? { connectionId, database, group } : { connectionId, database, schema, group },
    };
}

/** The "Tables" group node of a database (or of a schema). */
export function tableGroupNode(connectionId: number, database: string, schema: string | null): ExplorerNode {
    return groupNode(connectionId, database, schema, 'table');
}

/** Compact, explicitly approximate row count (statistics, not COUNT(*)). */
export function formatRowEstimate(rows: number | null): string | undefined {
    if (rows === null || rows < 0) {
        return undefined;
    }

    if (rows < 1000) {
        return `≈${rows}`;
    }

    const units: [number, string][] = [
        [1e9, 'B'],
        [1e6, 'M'],
        [1e3, 'k'],
    ];
    const [size, suffix] = units.find(([value]) => rows >= value)!;
    const value = rows / size;

    return `≈${value >= 100 ? Math.round(value) : value.toFixed(1).replace(/\.0$/, '')}${suffix}`;
}

export function objectNodes(group: ExplorerNode, objects: ObjectMeta[]): ExplorerNode[] {
    const location = group.location!;

    return objects
        .filter((object) => object.kind === location.group)
        .map((object) => {
            const objectLocation: ExplorerLocation = {
                connectionId: location.connectionId,
                database: location.database,
                schema: location.schema ?? null,
                object: object.name,
                objectKind: object.kind,
            };

            return {
                id: `${group.id}/${part('o', object.name)}`,
                label: object.name,
                kind: object.kind === 'table' ? 'table' : 'view',
                expandable: false,
                detail: object.kind === 'table' ? formatRowEstimate(object.rowEstimate) : undefined,
                title: [
                    object.name,
                    TYPE_LABELS[object.kind],
                    object.engine && `Engine: ${object.engine}`,
                    object.rowEstimate !== null && `≈ ${object.rowEstimate.toLocaleString()} rows (statistics estimate)`,
                    object.comment,
                ]
                    .filter(Boolean)
                    .join('\n'),
                location: objectLocation,
            };
        });
}

/** Procedures or functions of a group. Overloads get distinct ids (by specificName). */
export function routineNodes(group: ExplorerNode, routines: RoutineMeta[]): ExplorerNode[] {
    const location = group.location!;

    return routines
        .filter((routine) => routine.kind === location.group)
        .map((routine) => ({
            id: `${group.id}/${part('r', routine.specificName)}`,
            label: routine.name,
            kind: routine.kind,
            expandable: false,
            // Arguments are in the tooltip: in the row they would crowd out the name.
            detail: routine.kind === 'function' && routine.returnType ? `→ ${routine.returnType}` : undefined,
            title: [
                `${routine.name}(${routine.arguments ?? ''})`,
                TYPE_LABELS[routine.kind],
                routine.returnType && `Returns: ${routine.returnType}`,
                routine.language && `Language: ${routine.language}`,
                routine.comment,
            ]
                .filter(Boolean)
                .join('\n'),
            location: {
                connectionId: location.connectionId,
                database: location.database,
                schema: location.schema ?? null,
                object: routine.name,
                objectKind: routine.kind,
                specificName: routine.specificName,
                arguments: routine.arguments,
            },
        }));
}

/** Triggers of a group. Ids include the table: PostgreSQL names are unique per table only. */
export function triggerNodes(group: ExplorerNode, triggers: TriggerMeta[]): ExplorerNode[] {
    const location = group.location!;

    return triggers.map((trigger) => ({
        id: `${group.id}/${part('t', trigger.table)}/${part('o', trigger.name)}`,
        label: trigger.name,
        kind: 'trigger',
        expandable: false,
        muted: trigger.enabled === false,
        detail: trigger.enabled === false ? `${trigger.table} · disabled` : trigger.table,
        title: [
            trigger.name,
            [trigger.timing, trigger.events.join(' OR ')].filter(Boolean).join(' ') + ` ON ${trigger.table}`,
            trigger.enabled === false && 'Disabled',
        ]
            .filter(Boolean)
            .join('\n'),
        location: {
            connectionId: location.connectionId,
            database: location.database,
            schema: location.schema ?? null,
            object: trigger.name,
            objectKind: 'trigger',
            ...(trigger.enabled === null ? {} : { enabled: trigger.enabled }),
            table: trigger.table,
        },
    }));
}

/** Dotted display name of a table/view location: schema.table (database shown separately). */
export function qualifiedName(location: ExplorerLocation): string {
    return [location.schema, location.object].filter((value) => value !== null && value !== undefined && value !== '').join('.');
}
