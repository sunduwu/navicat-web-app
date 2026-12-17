import { describe, expect, it, vi } from 'vitest';
import type { ExplorerNode } from '@/types/explorer';
import type { MenuActionItem } from '@/types/menu';
import { importMenuEntries, importTargets } from '@/utils/importMenus';

const at = { connectionId: 4, database: 'shop' };
const table: ExplorerNode = { id: 't', label: 'orders', kind: 'table', expandable: false, location: { ...at, schema: 'sales', object: 'orders', objectKind: 'table' } };
const view: ExplorerNode = { id: 'v', label: 'totals', kind: 'view', expandable: false, location: { ...at, schema: null, object: 'totals', objectKind: 'view' } };
const schema: ExplorerNode = { id: 's', label: 'sales', kind: 'schema', expandable: true, location: { ...at, schema: 'sales' } };
const database: ExplorerNode = { id: 'd', label: 'shop', kind: 'database', expandable: true, location: at };
const group = (kind: 'table' | 'view'): ExplorerNode => ({ id: 'g', label: 'x', kind: 'object-group', expandable: true, location: { ...at, schema: 'sales', group: kind } });

const ALL = ['data.import', 'records.modify', 'schema.modify', 'sql.execute'];
const entries = (node: ExplorerNode, permissions = ALL, supportsSchemas = true) =>
    importMenuEntries(node, { supportsSchemas, permissions, open: vi.fn() }) as MenuActionItem[];

describe('import menus', () => {
    it('imports into a table', () => {
        expect(importTargets(table, true)).toEqual([{ kind: 'table', connectionId: 4, database: 'shop', schema: 'sales', table: 'orders' }]);
        expect(entries(table).map((entry) => entry.label)).toEqual(['Import…']);
    });

    it('imports into a new table or runs an SQL file in a database, schema or Tables group', () => {
        const place = { connectionId: 4, database: 'shop', schema: 'sales' };

        expect(importTargets(schema, true)).toEqual([
            { kind: 'new-table', ...place },
            { kind: 'sql', ...place },
        ]);
        expect(importTargets(group('table'), true)).toEqual(importTargets(schema, true));
        expect(importTargets(database, false)).toEqual([
            { kind: 'new-table', ...place, schema: null },
            { kind: 'sql', ...place, schema: null },
        ]);
        expect(entries(schema).map((entry) => entry.label)).toEqual(['Import into New Table…', 'Run SQL File…']);
    });

    it('offers nothing for a view or where tables do not live', () => {
        expect(importTargets(view, true)).toEqual([]);
        expect(importTargets(group('view'), true)).toEqual([]);
        // The tables of a PostgreSQL database are in its schemas.
        expect(importTargets(database, true)).toEqual([]);
        expect(entries(view)).toEqual([]);
    });

    it('names the permission that is missing', () => {
        expect(entries(table, ['records.modify'])[0]?.unavailable).toBe('Requires the “Import data” permission');
        expect(entries(table, ['data.import'])[0]?.unavailable).toBe('Requires the “Modify records” permission');
        expect(entries(table, ['data.import', 'records.modify'])[0]?.unavailable).toBeUndefined();
        expect(entries(schema, ['data.import', 'records.modify', 'sql.execute']).map((entry) => entry.unavailable)).toEqual([
            'Requires the “Modify schemas” permission',
            'Requires the “Modify schemas” permission',
        ]);
        expect(entries(schema, ['data.import', 'records.modify', 'schema.modify']).map((entry) => entry.unavailable)).toEqual([undefined, 'Requires the “Execute SQL” permission']);
    });

    it('opens the wizard for its target', () => {
        const open = vi.fn();
        const [entry] = importMenuEntries(table, { supportsSchemas: true, permissions: ALL, open }) as MenuActionItem[];

        entry!.action!();

        expect(open).toHaveBeenCalledWith({ kind: 'table', connectionId: 4, database: 'shop', schema: 'sales', table: 'orders' });
    });
});
