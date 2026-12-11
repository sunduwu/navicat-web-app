import { describe, expect, it } from 'vitest';
import { useTableDesigner } from '@/composables/useTableDesigner';
import type { ColumnDefinition, SchemaEditorInfo, TableDefinition } from '@/types/schema';

const info: SchemaEditorInfo = {
    types: ['int', 'varchar(255)'],
    defaultExpressions: ['CURRENT_TIMESTAMP'],
    referentialActions: ['NO ACTION', 'CASCADE'],
    indexMethods: [],
    supportsColumnOrder: true,
    supportsAutoIncrement: true,
    tableOptions: ['comment'],
};

function column(name: string, extra: Partial<ColumnDefinition> = {}): ColumnDefinition {
    return {
        name,
        originalName: name,
        type: 'int',
        nullable: false,
        default: { kind: 'none', value: null },
        autoIncrement: false,
        comment: null,
        charset: null,
        collation: null,
        onUpdate: null,
        generationExpression: null,
        lockReason: null,
        ...extra,
    };
}

function orders(): TableDefinition {
    return {
        name: 'orders',
        columns: [column('id', { autoIncrement: true }), column('customer_id'), column('total', { type: 'decimal(10,2)' }), column('doubled', { lockReason: 'Generated column', generationExpression: 'total * 2' })],
        primaryKey: ['id'],
        primaryKeyName: null,
        indexes: [
            { name: 'orders_customer_idx', originalName: 'orders_customer_idx', columns: ['customer_id'], kind: 'index', method: null, constraint: false, lockReason: null, definition: null },
            { name: 'orders_pair_idx', originalName: 'orders_pair_idx', columns: ['customer_id', 'total'], kind: 'unique', method: null, constraint: false, lockReason: null, definition: null },
        ],
        foreignKeys: [
            {
                name: 'orders_customer_fk',
                originalName: 'orders_customer_fk',
                columns: ['customer_id'],
                referencedSchema: null,
                referencedTable: 'customers',
                referencedColumns: ['id'],
                onUpdate: null,
                onDelete: 'CASCADE',
            },
        ],
        options: { comment: null, engine: 'InnoDB', charset: null, collation: null },
        checkConstraints: [],
        originalSql: null,
    };
}

describe('useTableDesigner', () => {
    it('primary key and auto increment columns stop allowing NULL', () => {
        const designer = useTableDesigner(null, info);
        designer.addColumn();
        designer.addColumn();
        expect(designer.model.columns.map((c) => c.nullable)).toEqual([true, true]);

        designer.togglePrimaryKey('column1');
        designer.updateColumn(1, { autoIncrement: true });
        expect(designer.model.columns.map((c) => c.nullable)).toEqual([false, false]);

        // NULL cannot be turned back on while the column is a key.
        designer.updateColumn(0, { nullable: true });
        expect(designer.model.columns[0]?.nullable).toBe(false);
    });

    it('dirty is false after reset and true after an edit', () => {
        const designer = useTableDesigner(orders(), info);
        expect(designer.dirty.value).toBe(false);

        designer.updateColumn(2, { nullable: true });
        expect(designer.dirty.value).toBe(true);

        designer.updateColumn(2, { nullable: false });
        expect(designer.dirty.value).toBe(false);

        designer.addColumn();
        expect(designer.dirty.value).toBe(true);
        designer.reset(orders());
        expect(designer.dirty.value).toBe(false);
        expect(designer.model.columns).toHaveLength(4);
    });

    it('renaming a column keeps originalName and updates pk/index/fk references', () => {
        const designer = useTableDesigner(orders(), info);

        designer.rename('column', 1, 'client_id');
        designer.rename('column', 0, 'order_id');

        expect(designer.model.columns[1]).toMatchObject({ name: 'client_id', originalName: 'customer_id' });
        expect(designer.model.primaryKey).toEqual(['order_id']);
        expect(designer.model.indexes.map((index) => index.columns)).toEqual([['client_id'], ['client_id', 'total']]);
        expect(designer.model.foreignKeys[0]?.columns).toEqual(['client_id']);

        designer.rename('index', 0, 'orders_client_idx');
        expect(designer.model.indexes[0]).toMatchObject({ name: 'orders_client_idx', originalName: 'orders_customer_idx' });
        designer.rename('foreignKey', 0, 'orders_client_fk');
        expect(designer.model.foreignKeys[0]).toMatchObject({ name: 'orders_client_fk', originalName: 'orders_customer_fk' });
    });

    it('typing a name that passes through another column\'s name leaves that column\'s keys alone', () => {
        const definition = orders();
        definition.columns.splice(2, 0, column('customer_id2'));
        definition.indexes.push({ name: 'orders_c2_idx', originalName: 'orders_c2_idx', columns: ['customer_id2'], kind: 'index', method: null, constraint: false, lockReason: null, definition: null });
        const designer = useTableDesigner(definition, info);

        // Backspace "customer_id2" to "customer_id", then type "_old" (one rename per keystroke).
        for (const name of ['customer_id', 'customer_id_', 'customer_id_o', 'customer_id_ol', 'customer_id_old']) {
            designer.rename('column', 2, name);
        }

        expect(designer.model.columns.map((c) => c.name)).toEqual(['id', 'customer_id', 'customer_id_old', 'total', 'doubled']);
        expect(designer.model.indexes.map((index) => index.columns)).toEqual([['customer_id'], ['customer_id', 'total'], ['customer_id_old']]);
        expect(designer.model.foreignKeys[0]?.columns).toEqual(['customer_id']);
    });

    it('removing a column cascades to empty indexes and foreign keys', () => {
        const designer = useTableDesigner(orders(), info);

        designer.removeColumn(1);

        expect(designer.model.columns.map((c) => c.name)).toEqual(['id', 'total', 'doubled']);
        expect(designer.model.indexes.map((index) => [index.name, index.columns])).toEqual([['orders_pair_idx', ['total']]]);
        expect(designer.model.foreignKeys).toEqual([]);

        designer.removeColumn(0);
        expect(designer.model.primaryKey).toEqual([]);
    });

    it('new columns have originalName null', () => {
        const designer = useTableDesigner(orders(), info);

        designer.addColumn();
        designer.addColumn();
        designer.addIndex();
        designer.addForeignKey();

        const added = designer.model.columns.slice(4);
        expect(added.map((c) => c.originalName)).toEqual([null, null]);
        expect(new Set(added.map((c) => c.name)).size).toBe(2);
        expect(added[0]).toMatchObject({ type: 'int', nullable: true, lockReason: null });
        expect(designer.model.indexes[2]?.originalName).toBeNull();
        expect(designer.model.foreignKeys[1]?.originalName).toBeNull();
    });

    it('moves columns and toggles the primary key', () => {
        const designer = useTableDesigner(orders(), info);

        designer.moveColumn(2, -1);
        expect(designer.model.columns.map((c) => c.name)).toEqual(['id', 'total', 'customer_id', 'doubled']);
        designer.moveColumn(0, -1);
        expect(designer.model.columns[0]?.name).toBe('id');

        designer.togglePrimaryKey('customer_id');
        expect(designer.model.primaryKey).toEqual(['id', 'customer_id']);
        designer.togglePrimaryKey('id');
        expect(designer.model.primaryKey).toEqual(['customer_id']);
    });

    it('problems flags duplicate names and zero columns', () => {
        const designer = useTableDesigner(orders(), info);
        expect(designer.problems.value).toEqual([]);

        designer.rename('column', 2, 'ID');
        designer.updateColumn(1, { type: ' ' });
        designer.rename('index', 1, 'orders_customer_idx');
        expect(designer.problems.value).toEqual([
            'Column “ID” appears more than once.',
            'Column “customer_id” needs a type.',
            'Index “orders_customer_idx” appears more than once.',
        ]);

        const empty = useTableDesigner(null, info);
        expect(empty.problems.value).toContain('A table needs at least one column.');
        expect(empty.problems.value).toContain('The table needs a name.');
    });

    it('locked columns cannot be edited except removed', () => {
        const designer = useTableDesigner(orders(), info);

        designer.updateColumn(3, { type: 'int', nullable: true });
        designer.rename('column', 3, 'tripled');
        expect(designer.model.columns[3]).toMatchObject({ name: 'doubled', type: 'int', nullable: false });
        expect(designer.dirty.value).toBe(false);

        designer.removeColumn(3);
        expect(designer.model.columns.map((c) => c.name)).toEqual(['id', 'customer_id', 'total']);
    });

    it('toDesired is a plain copy that later edits do not change', () => {
        const designer = useTableDesigner(orders(), info);
        const desired = designer.toDesired();

        designer.updateColumn(2, { type: 'int' });

        expect(desired.columns[2]?.type).toBe('decimal(10,2)');
        expect(desired).toEqual(orders());
    });
});
