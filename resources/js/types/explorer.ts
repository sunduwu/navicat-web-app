export type ExplorerNodeKind =
    | 'connection'
    | 'database'
    | 'schema'
    | 'object-group'
    | 'table'
    | 'view'
    | 'routine'
    | 'trigger'
    | 'event'
    | 'sequence';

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
    /** Connection nodes: live status indicator. */
    status?: 'connected' | 'disconnected' | 'busy' | 'error';
    /** Tooltip for the node (e.g. host and status). */
    title?: string;
}

/** Fetches the direct children of a node. Implemented against the API from Phase 3. */
export type ExplorerChildLoader = (node: ExplorerNode) => Promise<ExplorerNode[]>;

export interface ExplorerRow {
    node: ExplorerNode;
    depth: number;
    expanded: boolean;
    loading: boolean;
    error: string | null;
    parentId: string | null;
}
