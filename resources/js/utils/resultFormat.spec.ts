import { describe, expect, it } from 'vitest';
import type { CellValue, ResultColumnMeta } from '@/types/query';
import { copyValue, displayValue, toCsv, toJson, toTsv } from '@/utils/resultFormat';

const columns: ResultColumnMeta[] = [
    { name: 'id', type: 'int' },
    { name: 'note', type: 'text' },
    { name: 'id', type: 'int' },
];
const binary: CellValue = { type: 'binary', size: 3, previewBase64: btoa('\x00\xab\xff'), truncated: false };

describe('result formatting', () => {
    it('displays NULL and binary values', () => {
        expect(displayValue(null)).toBe('NULL');
        expect(displayValue(binary)).toBe('0x00ABFF (3 B)');
        expect(displayValue(false)).toBe('false');
        expect(copyValue(null)).toBe('');
        expect(copyValue(binary)).toBe('0x00ABFF');
    });

    it('writes CSV with quoting and formula protection', () => {
        const rows: CellValue[][] = [[1, 'a,"b"', null], [2, '=HYPERLINK("x")', 3]];

        expect(toCsv(columns, rows)).toBe('id,note,id\r\n1,"a,""b""",\r\n2,"\'=HYPERLINK(""x"")",3');
    });

    it('writes JSON with unique keys', () => {
        expect(JSON.parse(toJson(columns, [[1, 'x', 2]]))).toEqual([{ id: 1, note: 'x', id_2: 2 }]);
    });

    it('writes TSV without breaking rows', () => {
        expect(toTsv(columns, [[1, 'a\tb\nc', null]], true)).toBe('id\tnote\tid\n1\ta b c\t');
    });
});
