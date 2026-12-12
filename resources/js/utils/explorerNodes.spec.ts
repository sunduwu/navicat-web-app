import { describe, expect, it } from 'vitest';
import type { ConnectionProfile } from '@/types';
import type { ObjectMeta, RoutineMeta } from '@/types/explorer';
import {
    databaseNodes,
    formatRowEstimate,
    groupNode,
    groupNodes,
    groupSource,
    objectGroups,
    objectNodes,
    qualifiedName,
    routineNodes,
    schemaNodes,
    tableGroupNode,
    triggerNodes,
} from '@/utils/explorerNodes';

const mysql = { id: 3, type: 'mariadb', objectTypes: ['table', 'view', 'procedure', 'function', 'trigger'] } as ConnectionProfile;
const pgsql = { id: 4, type: 'pgsql', objectTypes: ['table', 'view', 'materialized_view', 'procedure', 'function', 'trigger'] } as ConnectionProfile;

const object = (name: string, kind: ObjectMeta['kind'], rowEstimate: number | null = null): ObjectMeta => ({
    name,
    schema: null,
    kind,
    comment: null,
    rowEstimate,
    engine: null,
});

describe('explorerNodes', () => {
    it('tableGroupNode matches the tree ids of the Tables group', () => {
        const [db] = databaseNodes(pgsql, [{ name: 'a/b', isSystem: false, charset: null, collation: null, sizeBytes: null }]);
        const [schema] = schemaNodes(db!, [{ name: 'sales x', isSystem: false, owner: null }]);
        const [group] = groupNodes(schema!, pgsql);
        const [mysqlGroup] = groupNodes(databaseNodes(mysql, [{ name: 'shop', isSystem: false, charset: null, collation: null, sizeBytes: null }])[0]!, mysql);

        expect(tableGroupNode(4, 'a/b', 'sales x')).toEqual(group);
        expect(tableGroupNode(3, 'shop', null)).toEqual(mysqlGroup);
    });

    it('groupNode matches the tree ids of every object group', () => {
        const [db] = databaseNodes(pgsql, [{ name: 'a/b', isSystem: false, charset: null, collation: null, sizeBytes: null }]);
        const [schema] = schemaNodes(db!, [{ name: 'sales x', isSystem: false, owner: null }]);
        const groups = groupNodes(schema!, pgsql);

        for (const kind of ['view', 'materialized_view', 'procedure', 'function', 'trigger'] as const) {
            expect(groupNode(4, 'a/b', 'sales x', kind)).toEqual(groups.find((group) => group.location?.group === kind));
        }

        const mysqlGroups = groupNodes(databaseNodes(mysql, [{ name: 'shop', isSystem: false, charset: null, collation: null, sizeBytes: null }])[0]!, mysql);
        expect(groupNode(3, 'shop', null, 'trigger')).toEqual(mysqlGroups.find((group) => group.location?.group === 'trigger'));
    });

    it('builds collision-free ids for names with separators', () => {
        const [db] = databaseNodes(mysql, [{ name: 'a/b:c', isSystem: false, charset: null, collation: null, sizeBytes: null }]);
        const [group] = groupNodes(db!, mysql);
        const [table] = objectNodes(group!, [object('x/y', 'table')]);

        expect(db!.id).toBe('conn:3/db:a%2Fb%3Ac');
        expect(table!.id).toBe('conn:3/db:a%2Fb%3Ac/g:table/o:x%2Fy');
        expect(table!.location).toEqual({ connectionId: 3, database: 'a/b:c', schema: null, object: 'x/y', objectKind: 'table' });
    });

    it('marks system databases and schemas', () => {
        const [db] = databaseNodes(pgsql, [{ name: 'template1', isSystem: true, charset: 'UTF8', collation: null, sizeBytes: null }]);
        const [schema] = schemaNodes(db!, [{ name: 'pg_catalog', isSystem: true, owner: 'postgres' }]);

        expect(db).toMatchObject({ muted: true, detail: 'system' });
        expect(schema).toMatchObject({ muted: true, location: { connectionId: 4, database: 'template1', schema: 'pg_catalog' } });
    });

    it('only offers object groups the engine has', () => {
        expect(objectGroups(mysql)).toEqual(['table', 'view', 'procedure', 'function', 'trigger']);
        expect(groupNodes(databaseNodes(mysql, [{ name: 'shop', isSystem: false, charset: null, collation: null, sizeBytes: null }])[0]!, mysql).map((node) => node.label))
            .toEqual(['Tables', 'Views', 'Procedures', 'Functions', 'Triggers']);
        expect(groupSource('materialized_view')).toBe('objects');
        expect(groupSource('function')).toBe('routines');
        expect(groupSource('trigger')).toBe('triggers');
    });

    it('lists only the objects of a group, views as leaf view nodes', () => {
        const [db] = databaseNodes(pgsql, [{ name: 'shop', isSystem: false, charset: null, collation: null, sizeBytes: null }]);
        const groups = groupNodes(db!, pgsql).slice(0, 3);
        const objects = [object('orders', 'table', 1500), object('big', 'view'), object('totals', 'materialized_view')];

        expect(objectNodes(groups[0]!, objects).map((node) => node.label)).toEqual(['orders']);
        expect(objectNodes(groups[1]!, objects)).toMatchObject([{ label: 'big', kind: 'view', expandable: false }]);
        expect(objectNodes(groups[2]!, objects)).toMatchObject([{ label: 'totals', kind: 'view' }]);
        expect(objectNodes(groups[0]!, objects)[0]!.detail).toBe('≈1.5k');
    });

    it('formats row estimates compactly and approximately', () => {
        expect(formatRowEstimate(null)).toBeUndefined();
        expect(formatRowEstimate(0)).toBe('≈0');
        expect(formatRowEstimate(999)).toBe('≈999');
        expect(formatRowEstimate(1000)).toBe('≈1k');
        expect(formatRowEstimate(123_456)).toBe('≈123k');
        expect(formatRowEstimate(2_500_000)).toBe('≈2.5M');
    });

    it('qualifies names with the schema only when there is one', () => {
        expect(qualifiedName({ connectionId: 1, database: 'shop', schema: 'sales', object: 'orders' })).toBe('sales.orders');
        expect(qualifiedName({ connectionId: 1, database: 'shop', schema: null, object: 'orders' })).toBe('orders');
    });

    it('gives overloaded routines distinct ids and filters them by group', () => {
        const [db] = databaseNodes(pgsql, [{ name: 'shop', isSystem: false, charset: null, collation: null, sizeBytes: null }]);
        const [schema] = schemaNodes(db!, [{ name: 'sales', isSystem: false, owner: null }]);
        const groups = groupNodes(schema!, pgsql);
        const functions = groups.find((group) => group.location?.group === 'function')!;
        const routine = (specificName: string, args: string, kind: RoutineMeta['kind'] = 'function'): RoutineMeta => ({
            name: 'order_total',
            schema: 'sales',
            kind,
            specificName,
            arguments: args,
            returnType: 'numeric',
            language: 'sql',
            comment: null,
        });

        const nodes = routineNodes(functions, [routine('101', 'p_id integer'), routine('102', 'p_id integer, p_tax numeric'), routine('103', '', 'procedure')]);

        expect(nodes).toHaveLength(2);
        expect(nodes[1]!.title).toContain('order_total(p_id integer, p_tax numeric)');
        expect(new Set(nodes.map((node) => node.id)).size).toBe(2);
        expect(nodes[1]).toMatchObject({
            label: 'order_total',
            kind: 'function',
            detail: '→ numeric',
            location: { database: 'shop', schema: 'sales', object: 'order_total', objectKind: 'function', specificName: '102' },
        });
    });

    it('builds trigger nodes with their table and disabled state', () => {
        const [db] = databaseNodes(pgsql, [{ name: 'shop', isSystem: false, charset: null, collation: null, sizeBytes: null }]);
        const triggers = groupNodes(db!, pgsql).find((group) => group.location?.group === 'trigger')!;

        const [first, second] = triggerNodes(triggers, [
            { name: 'audit', schema: null, table: 'orders', timing: 'AFTER', events: ['INSERT', 'UPDATE'], enabled: true },
            { name: 'audit', schema: null, table: 'customers', timing: 'BEFORE', events: ['DELETE'], enabled: false },
        ]);

        expect(first!.id).not.toBe(second!.id);
        expect(first).toMatchObject({ kind: 'trigger', detail: 'orders', muted: false, location: { objectKind: 'trigger', table: 'orders' } });
        expect(first!.title).toContain('AFTER INSERT OR UPDATE ON orders');
        expect(second).toMatchObject({ muted: true, detail: 'customers · disabled' });
        // The explorer offers Enable or Disable from the location.
        expect(first!.location).toMatchObject({ enabled: true });
        expect(second!.location).toMatchObject({ enabled: false });
    });
});
