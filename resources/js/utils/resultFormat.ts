import type { BinaryCell, CellValue, ResultColumnMeta } from '@/types/query';

export function isBinary(value: CellValue): value is BinaryCell {
    return typeof value === 'object' && value !== null && value.type === 'binary';
}

/** Hex of a binary cell's preview bytes. */
export function binaryHex(value: BinaryCell): string {
    let binary = '';

    try {
        binary = atob(value.previewBase64);
    } catch {
        return '';
    }

    let hex = '';

    for (let i = 0; i < binary.length; i++) {
        hex += binary.charCodeAt(i).toString(16).padStart(2, '0');
    }

    return hex;
}

export function formatBytes(size: number): string {
    if (size < 1024) {
        return `${size} B`;
    }

    if (size < 1024 ** 2) {
        return `${(size / 1024).toFixed(1)} KB`;
    }

    return size < 1024 ** 3 ? `${(size / 1024 ** 2).toFixed(1)} MB` : `${(size / 1024 ** 3).toFixed(2)} GB`;
}

/** Text shown in a grid cell. NULL is shown as the word NULL (styled apart by the grid). */
export function displayValue(value: CellValue): string {
    if (value === null) {
        return 'NULL';
    }

    if (isBinary(value)) {
        const hex = binaryHex(value);

        return `0x${hex.slice(0, 32).toUpperCase()}${hex.length > 32 || value.truncated ? '…' : ''} (${formatBytes(value.size)})`;
    }

    return String(value);
}

/**
 * Text copied for a cell. NULL copies as an empty string; binary as 0x-hex of the bytes
 * the server sent (a preview when `truncated`).
 */
export function copyValue(value: CellValue): string {
    if (value === null) {
        return '';
    }

    if (isBinary(value)) {
        return `0x${binaryHex(value).toUpperCase()}`;
    }

    return String(value);
}

/** Tab-separated rows (what spreadsheets paste), header optional. */
export function toTsv(columns: ResultColumnMeta[], rows: CellValue[][], withHeader = false): string {
    const clean = (text: string): string => text.replace(/[\t\r\n]+/g, ' ');
    const lines = rows.map((row) => row.map((value) => clean(copyValue(value))).join('\t'));

    return (withHeader ? [columns.map((column) => clean(column.name)).join('\t'), ...lines] : lines).join('\n');
}

function csvField(text: string): string {
    // Guard against spreadsheet formula injection (=, +, -, @ and control prefixes).
    const safe = /^[=+\-@\t\r]/.test(text) ? `'${text}` : text;

    return /[",\r\n]/.test(safe) || safe !== text ? `"${safe.replace(/"/g, '""')}"` : safe;
}

/** RFC 4180 CSV with a header row. NULL is written as an empty field. */
export function toCsv(columns: ResultColumnMeta[], rows: CellValue[][]): string {
    return [columns.map((column) => csvField(column.name)), ...rows.map((row) => row.map((value) => csvField(copyValue(value))))]
        .map((fields) => fields.join(','))
        .join('\r\n');
}

/** JSON array of objects keyed by column name (duplicate names get a numeric suffix). */
export function toJson(columns: ResultColumnMeta[], rows: CellValue[][]): string {
    const names: string[] = [];
    const used = new Map<string, number>();

    for (const column of columns) {
        const count = used.get(column.name) ?? 0;
        used.set(column.name, count + 1);
        names.push(count === 0 ? column.name : `${column.name}_${count + 1}`);
    }

    const objects = rows.map((row) =>
        Object.fromEntries(names.map((name, index) => {
            const value = row[index] ?? null;

            return [name, isBinary(value) ? `0x${binaryHex(value).toUpperCase()}` : value];
        })),
    );

    return JSON.stringify(objects, null, 2);
}

/** Save text as a file through the browser (no server round-trip). */
export function downloadText(filename: string, text: string, mime: string): void {
    const blob = new Blob([mime.startsWith('text/csv') ? '﻿' + text : text], { type: mime });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.setTimeout(() => URL.revokeObjectURL(url), 0);
}
