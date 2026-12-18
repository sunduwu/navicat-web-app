import { describe, expect, it } from 'vitest';
import { DEFAULT_CELL, useRowChanges } from '@/composables/useRowChanges';
import type { DataColumn } from '@/types/data';
import type { CellValue } from '@/types/query';

function column(name: string): DataColumn {
    return { name, dataType: 'text', nullable: true, default: null, autoIncrement: false, primaryKey: name === 'id', generated: false, binary: false, readOnly: null };
}

function setup(key: string[] | null = ['id']) {
    const columns = [column('id'), column('name'), column('qty')];
    const rows: CellValue[][] = [
        [1, 'apple', 5],
        [2, null, 12],
        [3, 'cherry', true],
    ];

    return useRowChanges({ columns: () => columns, rows: () => rows, key: () => key });
}

describe('useRowChanges', () => {
    it('tracks edited cells and forgets edits back to the original value', () => {
        const changes = setup();
        const first = { kind: 'existing', index: 0 } as const;

        changes.setCell(first, 1, 'Apple');
        changes.setCell(first, 2, '5');
        expect(changes.valueOf(first, 1)).toBe('Apple');
        expect(changes.isEdited(first, 1)).toBe(true);
        expect(changes.isEdited(first, 2)).toBe(false);
        expect(changes.count.value).toBe(1);

        changes.setCell(first, 1, 'apple');
        expect(changes.dirty.value).toBe(false);

        changes.setCell({ kind: 'existing', index: 2 }, 2, 'true');
        expect(changes.dirty.value).toBe(false);
    });

    it('distinguishes NULL from an empty string', () => {
        const changes = setup();
        const second = { kind: 'existing', index: 1 } as const;

        changes.setCell(second, 1, null);
        expect(changes.dirty.value).toBe(false);

        changes.setCell(second, 1, '');
        expect(changes.changes().changes).toEqual([{ type: 'update', key: { id: 2 }, values: { name: '' } }]);
    });

    it('builds deletes, then updates, then inserts', () => {
        const changes = setup();

        changes.setCell({ kind: 'existing', index: 2 }, 1, 'Cherry');
        changes.setCell({ kind: 'existing', index: 0 }, 2, null);
        changes.deleteRows([{ kind: 'existing', index: 1 }]);
        const added = changes.addRow();
        changes.setCell(added, 1, 'date');
        changes.setCell(added, 2, '');

        const { changes: payload, rows } = changes.changes();

        expect(payload).toEqual([
            { type: 'delete', key: { id: 2 } },
            { type: 'update', key: { id: 1 }, values: { qty: null } },
            { type: 'update', key: { id: 3 }, values: { name: 'Cherry' } },
            { type: 'insert', values: { name: 'date', qty: '' } },
        ]);
        expect(rows[3]).toEqual(added);
        expect(changes.count.value).toBe(4);
    });

    it('drops edits of deleted rows and restores them', () => {
        const changes = setup();
        const first = { kind: 'existing', index: 0 } as const;

        changes.setCell(first, 1, 'x');
        changes.deleteRows([first]);
        expect(changes.changes().changes).toEqual([{ type: 'delete', key: { id: 1 } }]);

        changes.restoreRows([first]);
        expect(changes.changes().changes).toEqual([{ type: 'update', key: { id: 1 }, values: { name: 'x' } }]);
    });

    it('removes new rows instead of deleting them, and resets', () => {
        const changes = setup();
        const added = changes.addRow();

        expect(changes.valueOf(added, 0)).toBe(DEFAULT_CELL);
        changes.deleteRows([added]);
        expect(changes.dirty.value).toBe(false);

        changes.addRow();
        changes.setCell({ kind: 'existing', index: 0 }, 1, 'x');
        changes.reset();
        expect(changes.count.value).toBe(0);
        expect(changes.valueOf({ kind: 'existing', index: 0 }, 1)).toBe('apple');
    });

    it('cannot update or delete rows without a key', () => {
        const changes = setup(null);

        changes.setCell({ kind: 'existing', index: 0 }, 1, 'x');
        changes.deleteRows([{ kind: 'existing', index: 1 }]);
        changes.addRow();

        expect(changes.changes().changes).toEqual([{ type: 'insert', values: {} }]);
    });
});
