import type { ImportFormat, ImportTableColumn } from '@/types/imports';

const EXTENSIONS: Record<string, ImportFormat> = {
    csv: 'csv',
    tsv: 'txt',
    txt: 'txt',
    json: 'json',
    jsonl: 'json',
    ndjson: 'json',
    xml: 'xml',
    xlsx: 'xlsx',
    sql: 'sql',
};

/** The format suggested by a file's extension; CSV when it says nothing. */
export function formatFromName(name: string): ImportFormat {
    const dot = name.lastIndexOf('.');

    return (dot >= 0 ? EXTENSIONS[name.slice(dot + 1).toLowerCase()] : undefined) ?? 'csv';
}

const loose = (name: string): string => name.toLowerCase().replace(/[\s_-]+/g, '');

/**
 * Each field's column: the one with the same name, else the one whose name differs only
 * in case, spaces, `_` and `-`. Exact matches are taken first; no column is used twice,
 * and generated columns never.
 */
export function matchColumns(fields: string[], columns: Pick<ImportTableColumn, 'name' | 'generated'>[]): Record<string, string | null> {
    const free = new Set(columns.filter((column) => !column.generated).map((column) => column.name));
    const mapping: Record<string, string | null> = Object.fromEntries(fields.map((field) => [field, null]));

    for (const field of fields) {
        if (free.has(field)) {
            mapping[field] = field;
            free.delete(field);
        }
    }

    for (const field of fields) {
        if (mapping[field] !== null) {
            continue;
        }

        const column = [...free].find((name) => loose(name) === loose(field));

        if (column !== undefined) {
            mapping[field] = column;
            free.delete(column);
        }
    }

    return mapping;
}

/** Columns that need a value, have no default and no field mapped to them. */
export function missingColumns(columns: ImportTableColumn[], mapping: Record<string, string | null>): string[] {
    const mapped = new Set(Object.values(mapping).filter((column): column is string => column !== null));

    return columns.filter((column) => !column.nullable && !column.hasDefault && !column.generated && !mapped.has(column.name)).map((column) => column.name);
}
