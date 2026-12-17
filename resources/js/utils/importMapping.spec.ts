import { describe, expect, it } from 'vitest';
import type { ImportTableColumn } from '@/types/imports';
import { formatFromName, matchColumns, missingColumns } from '@/utils/importMapping';

const column = (name: string, overrides: Partial<ImportTableColumn> = {}): ImportTableColumn => ({
    name,
    dataType: 'varchar(50)',
    kind: 'text',
    nullable: true,
    hasDefault: false,
    generated: false,
    ...overrides,
});

describe('importMapping', () => {
    it('matches fields to columns ignoring case, spaces, _ and -', () => {
        expect(matchColumns(['Full Name', 'E-Mail', 'id', 'extra'], [column('id'), column('full_name'), column('email')])).toEqual({
            'Full Name': 'full_name',
            'E-Mail': 'email',
            id: 'id',
            extra: null,
        });
    });

    it('prefers exact matches and never uses a column twice', () => {
        expect(matchColumns(['user_id', 'UserId', 'userid'], [column('userid')])).toEqual({ user_id: null, UserId: null, userid: 'userid' });
        expect(matchColumns(['a_b', 'a-b'], [column('ab')])).toEqual({ a_b: 'ab', 'a-b': null });
    });

    it('never matches a generated column', () => {
        expect(matchColumns(['total'], [column('total', { generated: true })])).toEqual({ total: null });
    });

    it('names the columns that need a value and have none', () => {
        const columns = [
            column('id', { nullable: false }),
            column('name', { nullable: false }),
            column('created', { nullable: false, hasDefault: true }),
            column('total', { nullable: false, generated: true }),
            column('note'),
        ];

        expect(missingColumns(columns, { a: 'name', b: null })).toEqual(['id']);
        expect(missingColumns(columns, { a: 'name', b: 'id' })).toEqual([]);
    });

    it('suggests a format from the file name', () => {
        expect(['a.csv', 'b.TSV', 'c.txt', 'd.json', 'e.jsonl', 'f.ndjson', 'g.xml', 'h.xlsx', 'i.sql', 'j.dat', 'noext'].map(formatFromName)).toEqual([
            'csv',
            'txt',
            'txt',
            'json',
            'json',
            'json',
            'xml',
            'xlsx',
            'sql',
            'csv',
            'csv',
        ]);
    });
});
