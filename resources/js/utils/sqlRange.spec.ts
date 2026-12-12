import { describe, expect, it } from 'vitest';
import { textInRange } from '@/utils/sqlRange';

describe('textInRange', () => {
    it('cuts one line', () => {
        expect(textInRange('SELECT 1; SELECT 2;', { startLine: 1, startColumn: 11, endLine: 1, endColumn: 19 })).toBe('SELECT 2');
    });

    it('cuts several lines and keeps their line breaks', () => {
        const sql = 'SELECT 1;\r\nSELECT\r\n  2\r\nFROM t;\r\n';

        expect(textInRange(sql, { startLine: 2, startColumn: 1, endLine: 4, endColumn: 7 })).toBe('SELECT\r\n  2\r\nFROM t');
    });

    it('counts UTF-16 units, as the server does', () => {
        expect(textInRange("SELECT '😀'; SELECT 'é'", { startLine: 1, startColumn: 14, endLine: 1, endColumn: 24 })).toBe("SELECT 'é'");
    });
});
