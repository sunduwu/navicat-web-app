export type ExplorerNodeKind =
    | 'connection'
    | 'database'
    | 'schema'
    | 'object-group'
    | 'table'
    | 'view'
    | 'routine'
    | 'procedure'
    | 'function'
    | 'trigger'
    | 'event'
    | 'sequence';

/** Table-like object kinds reported by the explorer API (TableInfo::$kind). */
export type MetadataObjectKind = 'table' | 'view' | 'materialized_view';

/** Routine kinds (RoutineInfo::$kind). */
export type RoutineKind = 'procedure' | 'function';

/** Every object group the explorer can list (DatabaseType::explorerObjectTypes). */
export type ExplorerObjectType = MetadataObjectKind | RoutineKind | 'trigger';

/**
 * Where a node lives on the server. Everything the explorer needs to load the node's
 * children or open it in a tab; never parsed back out of the node id.
 */
export interface ExplorerLocation {
    connectionId: number;
    database?: string;
    schema?: string | null;
    /** Object-group nodes: which kind of object they list. */
    group?: ExplorerObjectType;
    /** Object nodes: the object's name and kind. */
    object?: string;
    objectKind?: ExplorerObjectType;
    /** Routines: identifies one overload (PostgreSQL oid, otherwise the name). */
    specificName?: string;
    /** Routines: argument list, for display. */
    arguments?: string | null;
    /** Triggers: the table they are defined on. */
    table?: string;
    /** Triggers on engines that can switch them off (PostgreSQL): whether it is on. */
    enabled?: boolean;
}

export interface ExplorerNode {
    /** Globally unique and stable across reloads (e.g. "conn:3/db:shop/tables"). */
    id: string;
    label: string;
    kind: ExplorerNodeKind;
    /** Whether the node can have children; they are only fetched on first expand. */
    expandable: boolean;
    /** Engine type for connection nodes (icon/colour selection). */
    engine?: string;
    color?: string | null;
    /** Secondary text shown dimmed to the right of the label (e.g. row count). */
    detail?: string;
    /** Phase 9A: a connection another user shared (shown with a share mark). */
    shared?: boolean;
    /** Connection nodes: live status indicator. */
    status?: 'connected' | 'disconnected' | 'busy' | 'error';
    /** Tooltip for the node (e.g. host and status). */
    title?: string;
    /** Dim the node (system databases and schemas). */
    muted?: boolean;
    location?: ExplorerLocation;
}

/** Fetches the direct children of a node. */
export type ExplorerChildLoader = (node: ExplorerNode) => Promise<ExplorerNode[]>;

export interface ExplorerRow {
    node: ExplorerNode;
    depth: number;
    expanded: boolean;
    loading: boolean;
    error: string | null;
    parentId: string | null;
}

/* ----- Explorer API payloads (app/Http/Presenters/MetadataPresenter.php) ----- */

export interface DatabaseMeta {
    name: string;
    isSystem: boolean;
    charset: string | null;
    collation: string | null;
    sizeBytes: number | null;
}

export interface SchemaMeta {
    name: string;
    isSystem: boolean;
    owner: string | null;
}

export interface ObjectMeta {
    name: string;
    schema: string | null;
    kind: MetadataObjectKind;
    comment: string | null;
    /** Engine statistics estimate, never an exact count. */
    rowEstimate: number | null;
    engine: string | null;
}

export interface ColumnMeta {
    name: string;
    position: number;
    /** Native engine type, not normalised. */
    dataType: string;
    nullable: boolean;
    default: string | null;
    autoIncrement: boolean;
    primaryKey: boolean;
    length: number | null;
    precision: number | null;
    scale: number | null;
    collation: string | null;
    comment: string | null;
    generationExpression: string | null;
}

export interface IndexMeta {
    name: string;
    columns: string[];
    unique: boolean;
    primary: boolean;
    method: string | null;
    predicate: string | null;
    /** Non-key columns stored in the index (SQL Server INCLUDE). */
    included: string[];
}

export interface ForeignKeyMeta {
    name: string;
    columns: string[];
    referencedTable: { name: string; schema: string | null; database: string | null };
    referencedColumns: string[];
    onUpdate: string | null;
    onDelete: string | null;
}

export interface TableStructure {
    columns: ColumnMeta[];
    indexes: IndexMeta[];
    foreignKeys: ForeignKeyMeta[];
}

export interface RoutineMeta {
    name: string;
    schema: string | null;
    kind: RoutineKind;
    specificName: string;
    arguments: string | null;
    returnType: string | null;
    language: string | null;
    comment: string | null;
}

export interface TriggerMeta {
    name: string;
    schema: string | null;
    table: string;
    timing: string | null;
    events: string[];
    /** Null when the engine has no enable/disable state. */
    enabled: boolean | null;
}

/** CREATE statement; null when the account may not read the object's body. */
export interface ObjectDefinition {
    definition: string | null;
}

export interface SearchHit {
    type: ExplorerObjectType;
    name: string;
    schema: string | null;
    /** Triggers: their table. */
    table: string | null;
    /** Routines: identifies the overload. */
    specificName: string | null;
    /** Routine arguments or a trigger's table. */
    detail: string | null;
}

export interface SearchResult {
    results: SearchHit[];
    /** More objects matched than were returned. */
    truncated: boolean;
}
