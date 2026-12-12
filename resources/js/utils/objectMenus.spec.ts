import { describe, expect, it, vi } from 'vitest';
import type { ExplorerNode } from '@/types/explorer';
import type { MenuActionItem, MenuEntry } from '@/types/menu';
import type { ObjectEditorInfo } from '@/types/objects';
import { objectMenuEntries, type ObjectMenuContext } from '@/utils/objectMenus';

const pg: ObjectEditorInfo = {
    kinds: ['view', 'materialized_view', 'procedure', 'function', 'trigger'],
    rename: ['view', 'materialized_view', 'procedure', 'function', 'trigger'],
    triggerToggle: true,
    maintenance: ['analyze', 'vacuum'],
    definerClause: false,
};
const sqlite: ObjectEditorInfo = { kinds: ['view', 'trigger'], rename: [], triggerToggle: false, maintenance: ['analyze', 'vacuum'], definerClause: false };
const mysql: ObjectEditorInfo = { kinds: ['view', 'procedure', 'function', 'trigger'], rename: ['view'], triggerToggle: false, maintenance: ['analyze', 'optimize'], definerClause: true };

function context(info: ObjectMenuContext['info'], extra: Partial<ObjectMenuContext> = {}): ObjectMenuContext {
    return {
        info,
        supportsSchemas: true,
        canModify: true,
        canExecute: true,
        newObject: vi.fn(),
        openEditor: vi.fn(),
        objectAction: vi.fn(),
        maintenance: vi.fn(),
        ...extra,
    };
}

const items = (entries: MenuEntry[]): MenuActionItem[] => entries.filter((entry): entry is MenuActionItem => entry.type === 'item');
const labels = (entries: MenuEntry[]): string[] => items(entries).map((entry) => entry.label);

const schemaNode: ExplorerNode = { id: 's', label: 'sales', kind: 'schema', expandable: true, location: { connectionId: 4, database: 'shop', schema: 'sales' } };
const tableNode: ExplorerNode = {
    id: 't',
    label: 'orders',
    kind: 'table',
    expandable: false,
    location: { connectionId: 4, database: 'shop', schema: 'sales', object: 'orders', objectKind: 'table' },
};
const matviewNode: ExplorerNode = {
    id: 'm',
    label: 'totals',
    kind: 'view',
    expandable: false,
    location: { connectionId: 4, database: 'shop', schema: 'sales', object: 'totals', objectKind: 'materialized_view' },
};
const triggerNode = (enabled: boolean): ExplorerNode => ({
    id: 'tr',
    label: 'touch',
    kind: 'trigger',
    expandable: false,
    location: { connectionId: 4, database: 'shop', schema: 'sales', object: 'touch', objectKind: 'trigger', table: 'orders', enabled },
});

describe('objectMenuEntries', () => {
    it('offers the new objects the engine has on a schema', () => {
        expect(labels(objectMenuEntries(schemaNode, context(pg)))).toEqual(['New View…', 'New Materialized View…', 'New Procedure…', 'New Function…']);
        expect(labels(objectMenuEntries(schemaNode, context(sqlite)))).toEqual(['New View…']);
    });

    it('a new object opens with its location', () => {
        const ctx = context(pg);
        items(objectMenuEntries(schemaNode, ctx))[2]!.action!();

        expect(ctx.newObject).toHaveBeenCalledWith({ connectionId: 4, database: 'shop', schema: 'sales', kind: 'procedure', table: null });
    });

    it('on engines without schemas the database node gets them', () => {
        const database: ExplorerNode = { id: 'd', label: 'shop', kind: 'database', expandable: true, location: { connectionId: 3, database: 'shop' } };

        expect(labels(objectMenuEntries(database, context(mysql, { supportsSchemas: false })))).toEqual(['New View…', 'New Procedure…', 'New Function…']);
        expect(labels(objectMenuEntries(database, context(pg)))).toEqual([]);
    });

    it('a group offers its own kind; a table offers a trigger and maintenance', () => {
        const group: ExplorerNode = { id: 'g', label: 'Triggers', kind: 'object-group', expandable: true, location: { connectionId: 4, database: 'shop', schema: 'sales', group: 'trigger' } };

        expect(labels(objectMenuEntries(group, context(pg)))).toEqual(['New Trigger…']);
        expect(labels(objectMenuEntries(tableNode, context(mysql)))).toEqual(['New Trigger…', 'Analyze…', 'Optimize…']);
        expect(labels(objectMenuEntries(tableNode, context(pg)))).toEqual(['New Trigger…', 'Analyze…', 'Vacuum…']);

        const ctx = context(pg);
        items(objectMenuEntries(tableNode, ctx))[0]!.action!();
        expect(ctx.newObject).toHaveBeenCalledWith({ connectionId: 4, database: 'shop', schema: 'sales', kind: 'trigger', table: 'orders' });
    });

    it('a materialized view can be edited, renamed, dropped and refreshed', () => {
        const ctx = context(pg);
        const entries = objectMenuEntries(matviewNode, ctx);

        expect(labels(entries)).toEqual(['Edit Definition', 'Rename…', 'Drop…', 'Refresh']);
        items(entries)[3]!.action!();
        expect(ctx.objectAction).toHaveBeenCalledWith('refresh', { connectionId: 4, database: 'shop', schema: 'sales', kind: 'materialized_view', name: 'totals', table: null, lookupName: 'totals' });
    });

    it('refresh also needs sql.execute', () => {
        const refresh = items(objectMenuEntries(matviewNode, context(pg, { canExecute: false }))).find((entry) => entry.label === 'Refresh');

        expect(refresh?.unavailable).toContain('Execute SQL');
    });

    it('PostgreSQL triggers offer Enable or Disable by their state', () => {
        expect(labels(objectMenuEntries(triggerNode(true), context(pg)))).toEqual(['Rename…', 'Drop…', 'Disable']);
        expect(labels(objectMenuEntries(triggerNode(false), context(pg)))).toEqual(['Rename…', 'Drop…', 'Enable']);
        expect(labels(objectMenuEntries(triggerNode(true), context(mysql)))).toEqual(['Drop…']);
    });

    it('changes are disabled with the permission hint for read-only users', () => {
        const entries = items(objectMenuEntries(matviewNode, context(pg, { canModify: false })));

        expect(entries.find((entry) => entry.label === 'Edit Definition')?.unavailable).toBeUndefined();
        expect(entries.filter((entry) => entry.label !== 'Edit Definition').every((entry) => entry.unavailable?.includes('Modify schemas'))).toBe(true);
    });

    it('while the engine info loads, says so', () => {
        expect(labels(objectMenuEntries(tableNode, context('loading')))).toEqual(['Loading object actions…']);
        expect(objectMenuEntries(tableNode, context(null))).toEqual([]);
    });
});
