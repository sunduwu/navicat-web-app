import { describe, expect, it } from "vitest";
import type { DataColumn } from "@/types/data";
import { columnReadOnlyNote, columnWritable } from "@/utils/dataColumns";

function column(overrides: Partial<DataColumn> = {}): DataColumn {
    return {
        name: "c",
        dataType: "nvarchar(50)",
        nullable: true,
        default: null,
        autoIncrement: false,
        primaryKey: false,
        generated: false,
        binary: false,
        readOnly: null,
        ...overrides,
    };
}

describe("data columns", () => {
    it("writes plain columns only", () => {
        expect(columnWritable(column())).toBe(true);
        expect(columnWritable(column({ generated: true }))).toBe(false);
        expect(columnWritable(column({ binary: true }))).toBe(false);
        expect(columnWritable(column({ readOnly: "identity" }))).toBe(false);
    });

    it("says why a column is read-only", () => {
        expect(columnReadOnlyNote(column())).toBeNull();
        expect(columnReadOnlyNote(column({ generated: true }))).toBe(
            "generated (read-only)",
        );
        expect(columnReadOnlyNote(column({ binary: true }))).toBe(
            "binary (read-only here)",
        );
        expect(columnReadOnlyNote(column({ readOnly: "rowversion" }))).toBe(
            "rowversion (read-only)",
        );
    });
});
