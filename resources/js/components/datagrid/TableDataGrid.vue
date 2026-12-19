<script setup lang="ts">
import {
    CellStyleModule,
    ClientSideRowModelModule,
    ColumnAutoSizeModule,
    LargeTextEditorModule,
    ModuleRegistry,
    RowSelectionModule,
    TextEditorModule,
    TooltipModule,
    ValidationModule,
    type CellClassParams,
    type CellContextMenuEvent,
    type CellKeyDownEvent,
    type ColDef,
    type ColumnHeaderClickedEvent,
    type EditableCallbackParams,
    type GridApi,
    type GridReadyEvent,
    type ValueFormatterParams,
    type ValueSetterParams,
} from 'ag-grid-community';
import { AgGridVue } from 'ag-grid-vue3';
import { ClipboardCopy, Copy, Filter, Rows3, RotateCcw, Trash2, Undo2 } from 'lucide-vue-next';
import { computed, shallowRef, watch } from 'vue';
import { gridTheme } from '@/components/datagrid/gridTheme';
import { useContextMenu } from '@/composables/useContextMenu';
import { DEFAULT_CELL, isDefaultCell, type DefaultCell, type RowChanges, type RowRef } from '@/composables/useRowChanges';
import { useMessagesStore } from '@/stores/messages';
import type { DataColumn, SortClause, TableEditing } from '@/types/data';
import type { MenuEntry } from '@/types/menu';
import type { CellValue, ResultColumnMeta } from '@/types/query';
import { columnReadOnlyNote, columnWritable } from '@/utils/dataColumns';
import { copyValue, displayValue, isBinary, toJson, toTsv } from '@/utils/resultFormat';

ModuleRegistry.registerModules([
    ClientSideRowModelModule,
    CellStyleModule,
    ColumnAutoSizeModule,
    RowSelectionModule,
    TooltipModule,
    TextEditorModule,
    LargeTextEditorModule,
    ...(import.meta.env.DEV ? [ValidationModule] : []),
]);

const props = defineProps<{
    columns: DataColumn[];
    rows: CellValue[][];
    changes: RowChanges;
    editing: TableEditing;
    orderBy: SortClause[];
    /** Number of the first row of the page (for the row number column). */
    firstRowNumber: number;
    /** False while edits are pending: the page must not change under them. */
    canSort: boolean;
    /** The row of the change the server rejected, highlighted. */
    failedRow: RowRef | null;
}>();

const emit = defineEmits<{
    sort: [column: string];
    filterBy: [column: string, value: string | null];
    deleteRows: [rows: RowRef[]];
}>();

/** One grid row: a loaded row or a new one. */
interface GridRow {
    id: string;
    ref: RowRef;
}

/** Large values and multi-line text are edited in a popup text area. */
const LARGE_TEXT = 120;

const messages = useMessagesStore();
const contextMenu = useContextMenu();
const api = shallowRef<GridApi<GridRow> | null>(null);

const resultColumns = computed<ResultColumnMeta[]>(() => props.columns.map((column) => ({ name: column.name, type: column.dataType })));

const rowData = computed<GridRow[]>(() => [
    ...props.rows.map((_, index): GridRow => ({ id: `e${index}`, ref: { kind: 'existing', index } })),
    ...props.changes.inserted.value.map((row): GridRow => ({ id: `n${row.id}`, ref: { kind: 'new', id: row.id } })),
]);

function sameRow(a: RowRef | null, b: RowRef): boolean {
    return a !== null && a.kind === b.kind && (a.kind === 'new' ? b.kind === 'new' && a.id === b.id : b.kind === 'existing' && a.index === b.index);
}

const writable = columnWritable;

function canEditCell(row: GridRow | undefined, column: DataColumn): boolean {
    if (!row || !writable(column)) {
        return false;
    }

    return row.ref.kind === 'new' ? props.editing.insert : props.editing.update && !props.changes.isDeleted(row.ref);
}

/** Value for the grid: defaults are undefined so the editor starts empty. */
function cellValue(row: GridRow | undefined, index: number): CellValue | undefined {
    if (!row) {
        return null;
    }

    const value = props.changes.valueOf(row.ref, index);

    return isDefaultCell(value) ? undefined : value;
}

function sortMark(column: string): string {
    const sort = props.orderBy.find((candidate) => candidate.column === column);

    if (!sort) {
        return '';
    }

    return sort.direction === 'asc' ? ' ▲' : ' ▼';
}

function describe(column: DataColumn): string {
    return [
        `${column.name} · ${column.dataType}`,
        column.nullable ? null : 'NOT NULL',
        column.primaryKey ? 'primary key' : null,
        column.autoIncrement ? 'auto-increment' : null,
        column.default !== null ? `default ${column.default}` : null,
        columnReadOnlyNote(column),
    ]
        .filter((part) => part !== null)
        .join(' · ');
}

const columnDefs = computed<ColDef<GridRow>[]>(() => [
    {
        colId: '__n',
        headerName: '',
        valueGetter: (params) => {
            const row = params.data;

            if (!row) {
                return '';
            }

            return row.ref.kind === 'new' ? '+' : String(props.firstRowNumber + row.ref.index);
        },
        pinned: 'left',
        width: 60,
        resizable: false,
        suppressMovable: true,
        cellClass: 'data-rownum',
        cellClassRules: {
            'data-row-edited': (params) => !!params.data && props.changes.isRowEdited(params.data.ref),
            'data-row-deleted': (params) => !!params.data && props.changes.isDeleted(params.data.ref),
            'data-row-failed': (params) => !!params.data && sameRow(props.failedRow, params.data.ref),
        },
    },
    ...props.columns.map(
        (column, index): ColDef<GridRow> => ({
            colId: String(index),
            // CockroachDB's rowid: read for row keys, not shown.
            hide: column.hidden === true,
            headerName: column.name + sortMark(column.name),
            headerTooltip: describe(column) + (props.canSort ? '\nClick to sort.' : '\nApply or discard your changes to sort.'),
            valueGetter: (params) => cellValue(params.data, index),
            valueFormatter: (params: ValueFormatterParams<GridRow, CellValue | undefined>) => {
                if (params.value === undefined) {
                    return '(default)';
                }

                const text = displayValue(params.value);

                return text.length > 500 ? `${text.slice(0, 500)}…` : text;
            },
            editable: (params: EditableCallbackParams<GridRow>) => canEditCell(params.data, column),
            valueSetter: (params: ValueSetterParams<GridRow, CellValue | undefined>) => {
                if (!params.data || params.newValue === undefined) {
                    return false;
                }

                const text = params.newValue === null ? '' : String(params.newValue);

                // Leaving an empty editor on a NULL or default cell is not an edit:
                // an empty string is set explicitly from the context menu.
                if ((params.oldValue === null || params.oldValue === undefined) && text === '') {
                    return false;
                }

                props.changes.setCell(params.data.ref, index, text);

                return true;
            },
            cellEditorSelector: (params) => {
                const text = params.value === null || params.value === undefined ? '' : String(params.value);

                return text.length > LARGE_TEXT || text.includes('\n') || /text|json|xml|clob/i.test(column.dataType)
                    ? { component: 'agLargeTextCellEditor', popup: true, params: { maxLength: 1048576, rows: 10, cols: 60 } }
                    : { component: 'agTextCellEditor' };
            },
            cellClassRules: {
                'data-null': (params: CellClassParams<GridRow>) => params.value === null,
                'data-default': (params: CellClassParams<GridRow>) => params.value === undefined,
                'data-binary': (params: CellClassParams<GridRow>) => isBinary(params.value as CellValue),
                'data-number': (params: CellClassParams<GridRow>) => typeof params.value === 'number',
                'data-readonly': (params: CellClassParams<GridRow>) => !canEditCell(params.data, column) && params.data?.ref.kind === 'new',
                'data-edited': (params: CellClassParams<GridRow>) =>
                    !!params.data &&
                    (props.changes.isEdited(params.data.ref, index) || (params.data.ref.kind === 'new' && params.value !== undefined)),
                'data-row-deleted': (params: CellClassParams<GridRow>) => !!params.data && props.changes.isDeleted(params.data.ref),
                'data-row-failed': (params: CellClassParams<GridRow>) => !!params.data && sameRow(props.failedRow, params.data.ref),
            },
            minWidth: 60,
            maxWidth: 480,
        }),
    ),
]);

// Cell styles depend on the pending edits, which AG Grid does not observe.
watch(
    () => [props.changes.version.value, props.failedRow],
    () => api.value?.refreshCells({ force: true }),
);

function onReady(event: GridReadyEvent<GridRow>): void {
    api.value = event.api;
    autoSize();
}

function autoSize(): void {
    api.value?.autoSizeAllColumns();
}

function onHeaderClicked(event: ColumnHeaderClickedEvent<GridRow>): void {
    const id = 'getColId' in event.column ? event.column.getColId() : '__n';
    const column = props.columns[Number(id)];

    if (column && id !== '__n' && props.canSort) {
        emit('sort', column.name);
    }
}

async function copy(text: string, what: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(text);
    } catch {
        messages.push('error', `Could not copy the ${what}: clipboard access was denied.`);
    }
}

/** Rows to act on: the selected rows when the clicked one is among them, else the clicked one. */
function targetRows(row: GridRow | undefined): GridRow[] {
    const selected = api.value?.getSelectedRows() ?? [];

    if (selected.length > 0 && (!row || selected.includes(row))) {
        return selected;
    }

    return row ? [row] : [];
}

/** The values shown for rows (pending edits included), for copying. */
function shownValues(rows: GridRow[]): CellValue[][] {
    return rows.map((row) =>
        props.columns.map((_, index) => {
            const value = props.changes.valueOf(row.ref, index);

            return isDefaultCell(value) ? null : value;
        }),
    );
}

function onCellKeyDown(event: CellKeyDownEvent<GridRow>): void {
    const keyboard = event.event as KeyboardEvent | null | undefined;

    if (!keyboard || !(keyboard.ctrlKey || keyboard.metaKey) || !('column' in event)) {
        return;
    }

    const key = keyboard.key.toLowerCase();

    if (key === 'c') {
        keyboard.preventDefault();

        if (keyboard.shiftKey) {
            void copy(toTsv(resultColumns.value, shownValues(targetRows(event.data)), false), 'rows');
        } else if (event.column.getColId() !== '__n') {
            void copy(copyValue((event.value ?? null) as CellValue), 'value');
        }
    } else if (key === 'delete' && (props.editing.delete || props.editing.insert)) {
        keyboard.preventDefault();
        emit('deleteRows', targetRows(event.data).map((row) => row.ref));
    }
}

function setValue(row: GridRow, index: number, value: string | null | DefaultCell): void {
    props.changes.setCell(row.ref, index, value);
}

function onCellContextMenu(event: CellContextMenuEvent<GridRow>): void {
    const mouse = event.event as MouseEvent | null | undefined;
    const row = event.data;

    if (!mouse || !row) {
        return;
    }

    const index = event.column.getColId() === '__n' ? -1 : Number(event.column.getColId());
    const column = index === -1 ? undefined : props.columns[index];
    const rows = targetRows(row);
    const plural = rows.length > 1 ? `${rows.length} Rows` : 'Row';
    const value = (event.value ?? null) as CellValue;
    const editable = column !== undefined && canEditCell(row, column);
    const deletable = rows.some((entry) => (entry.ref.kind === 'new' ? true : props.editing.delete && !props.changes.isDeleted(entry.ref)));
    const restorable = rows.filter((entry) => props.changes.isDeleted(entry.ref));
    const entries: MenuEntry[] = [];

    if (column) {
        entries.push(
            { type: 'item', id: 'copy-value', label: 'Copy Value', icon: Copy, shortcut: 'Ctrl+C', action: () => void copy(copyValue(value), 'value') },
            { type: 'item', id: 'copy-column', label: 'Copy Column Name', action: () => void copy(column.name, 'column name') },
            { type: 'separator' },
            { type: 'item', id: 'set-null', label: 'Set to NULL', disabled: !editable || !column.nullable, action: () => setValue(row, index, null) },
            { type: 'item', id: 'set-empty', label: 'Set to Empty String', disabled: !editable, action: () => setValue(row, index, '') },
            ...(row.ref.kind === 'new'
                ? [{ type: 'item' as const, id: 'set-default', label: 'Set to Default', disabled: !editable, action: () => setValue(row, index, DEFAULT_CELL) }]
                : []),
            {
                type: 'item',
                id: 'revert-cell',
                label: 'Revert Cell',
                icon: Undo2,
                disabled: !props.changes.isEdited(row.ref, index),
                action: () => props.changes.revertCell(row.ref, index),
            },
            { type: 'separator' },
            {
                type: 'item',
                id: 'filter-by',
                label: value === null ? `Filter: ${column.name} IS NULL` : `Filter: ${column.name} = this value`,
                icon: Filter,
                disabled: !props.canSort || isBinary(value) || row.ref.kind === 'new',
                action: () => emit('filterBy', column.name, value === null ? null : copyValue(value)),
            },
            { type: 'separator' },
        );
    }

    entries.push(
        { type: 'item', id: 'copy-rows', label: `Copy ${plural}`, icon: Rows3, shortcut: 'Ctrl+Shift+C', action: () => void copy(toTsv(resultColumns.value, shownValues(rows)), 'rows') },
        { type: 'item', id: 'copy-rows-header', label: `Copy ${plural} with Header`, action: () => void copy(toTsv(resultColumns.value, shownValues(rows), true), 'rows') },
        { type: 'item', id: 'copy-rows-json', label: `Copy ${plural} as JSON`, icon: ClipboardCopy, action: () => void copy(toJson(resultColumns.value, shownValues(rows)), 'rows') },
        { type: 'separator' },
        {
            type: 'item',
            id: 'delete-rows',
            label: `Delete ${plural}`,
            icon: Trash2,
            shortcut: 'Ctrl+Delete',
            danger: true,
            disabled: !deletable,
            action: () => emit('deleteRows', rows.map((entry) => entry.ref)),
        },
        ...(restorable.length > 0
            ? [
                  {
                      type: 'item' as const,
                      id: 'restore-rows',
                      label: restorable.length > 1 ? `Restore ${restorable.length} Rows` : 'Restore Row',
                      icon: RotateCcw,
                      action: () => props.changes.restoreRows(restorable.map((entry) => entry.ref)),
                  },
              ]
            : []),
    );

    contextMenu.show(mouse, entries);
}

/** Selected rows (loaded and new), in grid order. */
function selected(): RowRef[] {
    return (api.value?.getSelectedRows() ?? []).map((row) => row.ref);
}

/** Scroll to a row and focus its first writable cell; with `edit`, start editing it. */
function focusRow(ref: RowRef, edit = true): void {
    const grid = api.value;
    const id = ref.kind === 'new' ? `n${ref.id}` : `e${ref.index}`;

    // The new row is rendered on the next tick.
    setTimeout(() => {
        const node = grid?.getRowNode(id);
        const first = props.columns.findIndex((column) => writable(column) && !column.autoIncrement);

        if (!grid || !node || node.rowIndex === null) {
            return;
        }

        grid.ensureIndexVisible(node.rowIndex);

        if (first !== -1) {
            grid.setFocusedCell(node.rowIndex, String(first));

            if (edit) {
                grid.startEditingCell({ rowIndex: node.rowIndex, colKey: String(first) });
            }
        }
    });
}

function stopEditing(): void {
    api.value?.stopEditing();
}

defineExpose({ autoSize, selected, focusRow, stopEditing });
</script>

<template>
    <AgGridVue
        class="table-data-grid h-full w-full"
        :theme="gridTheme"
        :row-data="rowData"
        :column-defs="columnDefs"
        :default-col-def="{ sortable: false, resizable: true }"
        :get-row-id="(params: { data: GridRow }) => params.data.id"
        :row-selection="{ mode: 'multiRow', checkboxes: false, headerCheckbox: false, enableClickSelection: true }"
        :suppress-drag-leave-hides-columns="true"
        :tooltip-show-delay="400"
        :animate-rows="false"
        :prevent-default-on-context-menu="true"
        :stop-editing-when-cells-lose-focus="true"
        @grid-ready="onReady"
        @cell-key-down="onCellKeyDown"
        @cell-context-menu="onCellContextMenu"
        @column-header-clicked="onHeaderClicked"
    />
</template>

<style>
.table-data-grid .data-null,
.table-data-grid .data-default {
    color: var(--c-fg-subtle);
    font-style: italic;
}

.table-data-grid .data-binary {
    color: var(--c-warning);
}

.table-data-grid .data-number {
    text-align: right;
}

.table-data-grid .data-edited {
    background: color-mix(in srgb, var(--c-accent) 16%, transparent);
}

.table-data-grid .data-row-deleted {
    text-decoration: line-through;
    color: var(--c-fg-subtle);
    background: color-mix(in srgb, var(--c-danger) 10%, transparent);
}

.table-data-grid .data-row-failed {
    background: color-mix(in srgb, var(--c-danger) 22%, transparent);
}

.table-data-grid .data-rownum {
    color: var(--c-fg-subtle);
    text-align: right;
    background: var(--c-surface-2);
}

.table-data-grid .data-rownum.data-row-edited {
    box-shadow: inset 3px 0 0 var(--c-accent);
}
</style>
