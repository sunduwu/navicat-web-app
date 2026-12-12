import { computed, ref, shallowRef, triggerRef } from 'vue';
import type { DataColumn, EditValue, RowChange } from '@/types/data';
import type { CellValue } from '@/types/query';
import { isBinary } from '@/utils/resultFormat';

/** A new row's cell left to the column's default (omitted from the INSERT). */
export const DEFAULT_CELL = Object.freeze({ type: 'default' as const });

export type DefaultCell = typeof DEFAULT_CELL;

export type DraftValue = EditValue | DefaultCell;

/** A row of the loaded page (by its index) or a row added in the grid (by its id). */
export type RowRef = { kind: 'existing'; index: number } | { kind: 'new'; id: number };

export function isDefaultCell(value: unknown): value is DefaultCell {
    return value === DEFAULT_CELL;
}

/** Whether an edited value is the same as what the server returned. */
function sameValue(original: CellValue, value: EditValue): boolean {
    if (original === null || value === null) {
        return original === value;
    }

    if (isBinary(original)) {
        return false;
    }

    // Numbers and booleans come back typed; edits are typed as text.
    return typeof value === 'string' && typeof original !== 'string' ? String(original) === value : original === value;
}

interface NewRow {
    id: number;
    values: DraftValue[];
}

/**
 * Pending edits of the table data viewer: changed cells of loaded rows, rows marked for
 * deletion and new rows. Nothing reaches the server until changes() is applied.
 *
 * Rows are referred to by their index in the current page, so the page must not change
 * while edits are pending (the viewer blocks paging, sorting and filtering until they
 * are applied or discarded).
 */
export function useRowChanges(source: { columns: () => DataColumn[]; rows: () => CellValue[][]; key: () => string[] | null }) {
    const edits = shallowRef(new Map<number, Map<number, EditValue>>());
    const deleted = shallowRef(new Set<number>());
    const inserted = ref<NewRow[]>([]);
    let nextId = 1;

    /** Bumped on every change, for views that redraw on it. */
    const version = ref(0);

    function touch(): void {
        triggerRef(edits);
        triggerRef(deleted);
        version.value++;
    }

    const count = computed(() => {
        void version.value;

        let changedRows = 0;

        for (const [index, cells] of edits.value) {
            if (cells.size > 0 && !deleted.value.has(index)) {
                changedRows++;
            }
        }

        return changedRows + deleted.value.size + inserted.value.length;
    });

    const dirty = computed(() => count.value > 0);

    function newRow(id: number): NewRow | undefined {
        return inserted.value.find((row) => row.id === id);
    }

    /** The value shown for a cell: the pending one, else the loaded one. */
    function valueOf(row: RowRef, column: number): CellValue | DefaultCell {
        if (row.kind === 'new') {
            return newRow(row.id)?.values[column] ?? DEFAULT_CELL;
        }

        const cells = edits.value.get(row.index);

        return cells?.has(column) ? (cells.get(column) as EditValue) : (source.rows()[row.index]?.[column] ?? null);
    }

    function isEdited(row: RowRef, column: number): boolean {
        return row.kind === 'existing' && (edits.value.get(row.index)?.has(column) ?? false);
    }

    function isDeleted(row: RowRef): boolean {
        return row.kind === 'existing' && deleted.value.has(row.index);
    }

    function isRowEdited(row: RowRef): boolean {
        return row.kind === 'existing' && (edits.value.get(row.index)?.size ?? 0) > 0;
    }

    function setCell(row: RowRef, column: number, value: DraftValue): void {
        if (row.kind === 'new') {
            const target = newRow(row.id);

            if (target) {
                target.values[column] = value;
                touch();
            }

            return;
        }

        if (isDefaultCell(value)) {
            return; // only new rows have defaults
        }

        const original = source.rows()[row.index]?.[column] ?? null;
        const cells = edits.value.get(row.index) ?? new Map<number, EditValue>();

        if (sameValue(original, value)) {
            cells.delete(column);
        } else {
            cells.set(column, value);
        }

        if (cells.size > 0) {
            edits.value.set(row.index, cells);
        } else {
            edits.value.delete(row.index);
        }

        touch();
    }

    function revertCell(row: RowRef, column: number): void {
        if (row.kind === 'existing') {
            edits.value.get(row.index)?.delete(column);
        } else {
            const target = newRow(row.id);

            if (target) {
                target.values[column] = DEFAULT_CELL;
            }
        }

        touch();
    }

    /** Adds an empty row (every cell left to its default) and returns it. */
    function addRow(values?: DraftValue[]): RowRef {
        const id = nextId++;
        inserted.value.push({ id, values: values ?? source.columns().map(() => DEFAULT_CELL) });
        touch();

        return { kind: 'new', id };
    }

    /** Marks loaded rows for deletion; new rows are simply dropped. */
    function deleteRows(rows: RowRef[]): void {
        for (const row of rows) {
            if (row.kind === 'new') {
                inserted.value = inserted.value.filter((candidate) => candidate.id !== row.id);
            } else {
                deleted.value.add(row.index);
            }
        }

        touch();
    }

    function restoreRows(rows: RowRef[]): void {
        for (const row of rows) {
            if (row.kind === 'existing') {
                deleted.value.delete(row.index);
            }
        }

        touch();
    }

    function reset(): void {
        edits.value = new Map();
        deleted.value = new Set();
        inserted.value = [];
        version.value++;
    }

    /** The saved key of a row; null when the table has none or it is binary. */
    function keyOf(index: number): Record<string, EditValue> | null {
        const columns = source.columns();
        const row = source.rows()[index];
        const key = source.key();

        if (!row || !key) {
            return null;
        }

        const values: Record<string, EditValue> = {};

        for (const name of key) {
            const position = columns.findIndex((column) => column.name === name);
            const value = position === -1 ? undefined : row[position];

            if (value === undefined || isBinary(value)) {
                return null;
            }

            values[name] = value;
        }

        return values;
    }

    /**
     * The pending edits as API changes, with the row each one comes from (to point at
     * a change the server rejected). Deletes run first, so a new row may reuse the key
     * of a deleted one; then updates; then inserts.
     */
    function changes(): { changes: RowChange[]; rows: RowRef[] } {
        const columns = source.columns();
        const result: RowChange[] = [];
        const rows: RowRef[] = [];

        for (const index of [...deleted.value].sort((a, b) => a - b)) {
            const key = keyOf(index);

            if (key) {
                result.push({ type: 'delete', key });
                rows.push({ kind: 'existing', index });
            }
        }

        for (const [index, cells] of [...edits.value].sort((a, b) => a[0] - b[0])) {
            const key = keyOf(index);

            if (!key || deleted.value.has(index) || cells.size === 0) {
                continue;
            }

            const values: Record<string, EditValue> = {};

            for (const [column, value] of [...cells].sort((a, b) => a[0] - b[0])) {
                const name = columns[column]?.name;

                if (name !== undefined) {
                    values[name] = value;
                }
            }

            result.push({ type: 'update', key, values });
            rows.push({ kind: 'existing', index });
        }

        for (const row of inserted.value) {
            const values: Record<string, EditValue> = {};

            row.values.forEach((value, column) => {
                const name = columns[column]?.name;

                if (!isDefaultCell(value) && name !== undefined) {
                    values[name] = value;
                }
            });

            result.push({ type: 'insert', values });
            rows.push({ kind: 'new', id: row.id });
        }

        return { changes: result, rows };
    }

    return {
        version,
        count,
        keyOf,
        dirty,
        inserted,
        valueOf,
        isEdited,
        isDeleted,
        isRowEdited,
        setCell,
        revertCell,
        addRow,
        deleteRows,
        restoreRows,
        reset,
        changes,
    };
}

export type RowChanges = ReturnType<typeof useRowChanges>;
