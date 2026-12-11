<script setup lang="ts">
import {
    CellStyleModule,
    ClientSideRowModelModule,
    ColumnAutoSizeModule,
    ModuleRegistry,
    RowSelectionModule,
    TooltipModule,
    ValidationModule,
    themeQuartz,
    type CellContextMenuEvent,
    type CellKeyDownEvent,
    type ColDef,
    type GridApi,
    type GridReadyEvent,
    type ValueFormatterParams,
} from 'ag-grid-community';
import { AgGridVue } from 'ag-grid-vue3';
import { ClipboardCopy, Copy, Rows3 } from 'lucide-vue-next';
import { computed, shallowRef } from 'vue';
import { useContextMenu } from '@/composables/useContextMenu';
import { useMessagesStore } from '@/stores/messages';
import type { CellValue, ResultColumnMeta } from '@/types/query';
import { copyValue, displayValue, isBinary, toJson, toTsv } from '@/utils/resultFormat';

ModuleRegistry.registerModules([
    ClientSideRowModelModule,
    CellStyleModule,
    ColumnAutoSizeModule,
    RowSelectionModule,
    TooltipModule,
    ...(import.meta.env.DEV ? [ValidationModule] : []),
]);

const props = defineProps<{
    columns: ResultColumnMeta[];
    rows: CellValue[][];
}>();

/** A row with its position in the result (kept through client-side sorting). */
interface GridRow {
    n: number;
    values: CellValue[];
}

const messages = useMessagesStore();
const contextMenu = useContextMenu();
const api = shallowRef<GridApi<GridRow> | null>(null);

/** Colours come from the app's design tokens, so the grid follows the light/dark theme. */
const theme = themeQuartz.withParams({
    backgroundColor: 'var(--c-surface)',
    foregroundColor: 'var(--c-fg)',
    headerBackgroundColor: 'var(--c-surface-2)',
    headerTextColor: 'var(--c-fg-muted)',
    borderColor: 'var(--c-border)',
    accentColor: 'var(--c-accent)',
    rowHoverColor: 'var(--c-hover)',
    selectedRowBackgroundColor: 'var(--c-selected)',
    oddRowBackgroundColor: 'var(--c-surface)',
    fontFamily: 'var(--font-mono)',
    headerFontFamily: 'var(--font-sans)',
    fontSize: 12,
    headerFontSize: 11.5,
    rowHeight: 24,
    headerHeight: 28,
    cellHorizontalPadding: 8,
    wrapperBorderRadius: 0,
    borderRadius: 2,
    wrapperBorder: false,
});

const rowData = computed<GridRow[]>(() => props.rows.map((values, index) => ({ n: index + 1, values })));

function compare(a: CellValue, b: CellValue): number {
    if (a === b) {
        return 0;
    }

    if (a === null) {
        return -1;
    }

    if (b === null) {
        return 1;
    }

    if (typeof a === 'number' && typeof b === 'number') {
        return a - b;
    }

    if (isBinary(a) || isBinary(b)) {
        return displayValue(a).localeCompare(displayValue(b));
    }

    const numberA = Number(a);
    const numberB = Number(b);

    // Engines return DECIMAL and BIGINT as strings: compare them as numbers.
    if (typeof a === 'string' && typeof b === 'string' && a.trim() !== '' && b.trim() !== '' && !Number.isNaN(numberA) && !Number.isNaN(numberB)) {
        return numberA - numberB;
    }

    return String(a).localeCompare(String(b), undefined, { numeric: true });
}

const columnDefs = computed<ColDef<GridRow>[]>(() => [
    {
        colId: '__n',
        headerName: '',
        valueGetter: (params) => params.data?.n,
        pinned: 'left',
        width: 52,
        sortable: false,
        resizable: false,
        suppressMovable: true,
        cellClass: 'result-rownum',
    },
    ...props.columns.map(
        (column, index): ColDef<GridRow> => ({
            colId: String(index),
            headerName: column.name,
            headerTooltip: column.type ? `${column.name} · ${column.type}` : column.name,
            valueGetter: (params) => params.data?.values[index] ?? null,
            valueFormatter: (params: ValueFormatterParams<GridRow, CellValue>) => {
                const text = displayValue(params.value ?? null);

                // Long values: the grid shows the start; copy gets the full value.
                return text.length > 500 ? `${text.slice(0, 500)}…` : text;
            },
            comparator: (a: CellValue, b: CellValue) => compare(a, b),
            cellClassRules: {
                'result-null': (params) => params.value === null,
                'result-binary': (params) => isBinary(params.value as CellValue),
                'result-number': (params) => typeof params.value === 'number',
            },
            minWidth: 60,
            maxWidth: 480,
        }),
    ),
]);

function onReady(event: GridReadyEvent<GridRow>): void {
    api.value = event.api;
    autoSize();
}

function autoSize(): void {
    // Fit columns to their content (rendered rows only, so it stays cheap).
    api.value?.autoSizeAllColumns();
}

async function copy(text: string, what: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(text);
    } catch {
        messages.push('error', `Could not copy the ${what}: clipboard access was denied.`);
    }
}

/** Rows to act on: the selected rows, else the given row. */
function targetRows(row: GridRow | undefined): GridRow[] {
    const selected = api.value?.getSelectedRows() ?? [];

    if (selected.length > 0 && (!row || selected.includes(row))) {
        return [...selected].sort((a, b) => a.n - b.n);
    }

    return row ? [row] : [];
}

function onCellKeyDown(event: CellKeyDownEvent<GridRow>): void {
    const keyboard = event.event as KeyboardEvent | null | undefined;

    if (!keyboard || !(keyboard.ctrlKey || keyboard.metaKey) || keyboard.key.toLowerCase() !== 'c' || !('column' in event)) {
        return;
    }

    keyboard.preventDefault();

    if (keyboard.shiftKey) {
        const rows = targetRows(event.data);
        void copy(toTsv(props.columns, rows.map((row) => row.values), false), 'rows');
    } else if (event.column.getColId() !== '__n') {
        void copy(copyValue((event.value ?? null) as CellValue), 'value');
    }
}

function onCellContextMenu(event: CellContextMenuEvent<GridRow>): void {
    const mouse = event.event as MouseEvent | null | undefined;
    const row = event.data;

    if (!mouse || !row) {
        return;
    }

    const isValueCell = event.column.getColId() !== '__n';
    const rows = targetRows(row);
    const plural = rows.length > 1 ? `${rows.length} Rows` : 'Row';
    const columnName = isValueCell ? (props.columns[Number(event.column.getColId())]?.name ?? '') : '';

    contextMenu.show(mouse, [
        ...(isValueCell
            ? [
                  {
                      type: 'item' as const,
                      id: 'copy-value',
                      label: 'Copy Value',
                      icon: Copy,
                      shortcut: 'Ctrl+C',
                      action: () => void copy(copyValue((event.value ?? null) as CellValue), 'value'),
                  },
                  { type: 'item' as const, id: 'copy-column', label: 'Copy Column Name', action: () => void copy(columnName, 'column name') },
                  { type: 'separator' as const },
              ]
            : []),
        {
            type: 'item',
            id: 'copy-rows',
            label: `Copy ${plural}`,
            icon: Rows3,
            shortcut: 'Ctrl+Shift+C',
            action: () => void copy(toTsv(props.columns, rows.map((entry) => entry.values)), 'rows'),
        },
        {
            type: 'item',
            id: 'copy-rows-header',
            label: `Copy ${plural} with Header`,
            action: () => void copy(toTsv(props.columns, rows.map((entry) => entry.values), true), 'rows'),
        },
        {
            type: 'item',
            id: 'copy-rows-json',
            label: `Copy ${plural} as JSON`,
            icon: ClipboardCopy,
            action: () => void copy(toJson(props.columns, rows.map((entry) => entry.values)), 'rows'),
        },
    ]);
}

defineExpose({ autoSize });
</script>

<template>
    <AgGridVue
        class="result-grid h-full w-full"
        :theme="theme"
        :row-data="rowData"
        :column-defs="columnDefs"
        :default-col-def="{ sortable: true, resizable: true }"
        :row-selection="{ mode: 'multiRow', checkboxes: false, headerCheckbox: false, enableClickSelection: true }"
        :suppress-drag-leave-hides-columns="true"
        :tooltip-show-delay="400"
        :animate-rows="false"
        :prevent-default-on-context-menu="true"
        @grid-ready="onReady"
        @cell-key-down="onCellKeyDown"
        @cell-context-menu="onCellContextMenu"
    />
</template>

<style>
.result-grid .result-null {
    color: var(--c-fg-subtle);
    font-style: italic;
}

.result-grid .result-binary {
    color: var(--c-warning);
}

.result-grid .result-number {
    text-align: right;
}

.result-grid .result-rownum {
    color: var(--c-fg-subtle);
    text-align: right;
    background: var(--c-surface-2);
}
</style>
