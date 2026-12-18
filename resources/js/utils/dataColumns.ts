import type { DataColumn } from "@/types/data";

/** Whether the data grid may write this column. */
export function columnWritable(column: DataColumn): boolean {
    return !column.generated && !column.binary && column.readOnly === null;
}

/** Why the column is read-only, for its header tooltip; null when it is writable. */
export function columnReadOnlyNote(column: DataColumn): string | null {
    if (column.generated) {
        return "generated (read-only)";
    }

    if (column.binary) {
        return "binary (read-only here)";
    }

    return column.readOnly !== null ? `${column.readOnly} (read-only)` : null;
}
