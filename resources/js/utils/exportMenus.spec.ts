import { describe, expect, it, vi } from 'vitest';
import type { ExplorerNode } from '@/types/explorer';
import type { MenuActionItem } from '@/types/menu';
import { exportMenuEntries, exportTarget } from '@/utils/exportMenus';

const at = { connectionId: 4, database: 'shop' };
const table: ExplorerNode = { id: 't', label: 'orders', kind: 'table', expandable: false, location: { ...at, schema: 'sales', object: 'orders', objectKind: 'table' } };
const view: ExplorerNode = { id: 'v', label: 'totals', kind: 'view', expandable: false, location: { ...at, schema: null, object: 'totals', objectKind: 'view' } };
const matview: ExplorerNode = { ...view, location: { ...view.location!, objectKind: 'materialized_view' } };
const schema: ExplorerNode = { id: 's', label: 'sales', kind: 'schema', expandable: true, location: { ...at, schema: 'sales' } };
const database: ExplorerNode = { id: 'd', label: 'shop', kind: 'database', expandable: true, location: at };
const group = (kind: 'table' | 'view' | 'trigger'): ExplorerNode => ({ id: 'g', label: 'x', kind: 'object-group', expandable: true, location: { ...at, schema: 'sales', group: kind } });
const trigger: ExplorerNode = { id: 'r', label: 'r', kind: 'trigger', expandable: false, location: { ...at, object: 'r', objectKind: 'trigger' } };
const connection: ExplorerNode = { id: 'conn:4', label: 'c', kind: 'connection', expandable: true, location: { connectionId: 4 } };

describe('export menus', () => {
    it('exports a table or a view', () => {
        expect(exportTarget(table, true)).toEqual({ kind: 'table', connectionId: 4, database: 'shop', schema: 'sales', table: 'orders', isView: false });
        expect(exportTarget(view, false)).toMatchObject({ table: 'totals', schema: null, isView: true });
        expect(exportTarget(matview, true)).toMatchObject({ isView: true });
    });

    it('exports the tables of a database, schema or Tables group', () => {
        const tables = { kind: 'tables', connectionId: 4, database: 'shop', schema: 'sales' };

        expect(exportTarget(schema, true)).toEqual(tables);
        expect(exportTarget(group('table'), true)).toEqual(tables);
        expect(exportTarget(database, false)).toEqual({ ...tables, schema: null });
    });

    it('offers nothing where there is nothing to export', () => {
        // The tables of a PostgreSQL database are in its schemas.
        expect(exportTarget(database, true)).toBeNull();
        expect(exportTarget(group('trigger'), true)).toBeNull();
        expect(exportTarget(trigger, true)).toBeNull();
        expect(exportTarget(connection, true)).toBeNull();
        expect(exportTarget(null, true)).toBeNull();
        expect(exportMenuEntries(trigger, { supportsSchemas: true, canExport: true, open: vi.fn() })).toEqual([]);
    });

    it('opens the dialog from the menu', () => {
        const open = vi.fn();
        const entry = exportMenuEntries(table, { supportsSchemas: true, canExport: true, open })[0] as MenuActionItem;

        expect(entry.label).toBe('Export…');
        expect(entry.unavailable).toBeUndefined();
        entry.action!();
        expect(open).toHaveBeenCalledWith(exportTarget(table, true));
        expect((exportMenuEntries(schema, { supportsSchemas: true, canExport: true, open })[0] as MenuActionItem).label).toBe('Export Tables…');
    });

    it('is disabled with the hint without the permission', () => {
        const entry = exportMenuEntries(table, { supportsSchemas: true, canExport: false, open: vi.fn() })[0] as MenuActionItem;

        expect(entry.unavailable).toContain('Export data');
    });
});
