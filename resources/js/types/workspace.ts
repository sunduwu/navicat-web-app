/**
 * Workspace tab kinds. Phase 1 ships informational/settings tabs; Phase 3 adds the
 * multi-instance 'structure' (tables, views) and 'definition' (procedures,
 * functions, triggers) tabs, one per object; Phase 4 the SQL editor's 'query' tabs.
 * Phase 5 adds 'data' (table rows); Phase 6A 'new-table' (the table designer for a table
 * that does not exist yet; existing tables are designed in their 'structure' tab).
 * Phase 6B turns 'definition' into the object editor (views and materialized views
 * too) and adds 'new-object' (a view, routine or trigger that does not exist yet).
 * Phase 7A adds 'exports' (the user's background exports); 7B 'imports'.
 * Phase 9A adds the administration tabs: 'users', 'roles' and 'audit'.
 * Phase 9C adds 'monitor' (what runs on one connection's server), one per connection.
 */
export const TAB_KINDS = ['welcome', 'engines', 'shortcuts', 'settings', 'structure', 'definition', 'query', 'data', 'new-table', 'new-object', 'exports', 'imports', 'users', 'roles', 'audit', 'backups', 'monitor'] as const;

export type TabKind = (typeof TAB_KINDS)[number];

export interface WorkspaceTab {
    id: string;
    kind: TabKind;
    title: string;
    /** Kind-specific parameters (e.g. connection id + table name in later phases). Must be JSON-serialisable. */
    params: Record<string, string | number | boolean | null>;
}

export interface OpenTabOptions {
    title?: string;
    params?: WorkspaceTab['params'];
    /**
     * Singleton key: opening a tab with the same kind + key focuses the existing tab
     * instead of creating a duplicate. Defaults to the kind itself.
     */
    key?: string;
}

export function isTabKind(value: unknown): value is TabKind {
    return typeof value === 'string' && (TAB_KINDS as readonly string[]).includes(value);
}
