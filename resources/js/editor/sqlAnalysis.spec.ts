import { describe, expect, it } from 'vitest';
import {
    formatterLanguage,
    keywordsFor,
    languageFor,
    completionContext,
    errorLineInStatement,
    maskLiterals,
    quoteIdentifier,
    statementBounds,
    tableReferences,
} from '@/editor/sqlAnalysis';

describe('maskLiterals', () => {
    it('blanks strings and comments but keeps offsets and quoted identifiers', () => {
        const sql = "SELECT 'a;b', `x;y` -- c;d\nFROM t /* e;f */";
        const masked = maskLiterals(sql);

        expect(masked).toHaveLength(sql.length);
        expect(masked).toBe(`SELECT '   ', \`x;y\` ${' '.repeat(6)}\nFROM t ${' '.repeat(9)}`);
    });

    it('handles doubled and backslash-escaped quotes', () => {
        expect(maskLiterals("'it''s' x")).toBe("'     ' x");
        expect(maskLiterals("'a\\'b' x")).toBe("'    ' x");
    });
});

describe('statementBounds', () => {
    it('finds the statement around the cursor, ignoring semicolons in strings', () => {
        const sql = "SELECT 1; SELECT ';' FROM t; SELECT 3";
        const cursor = sql.indexOf('FROM');

        expect(sql.slice(statementBounds(sql, cursor).start, statementBounds(sql, cursor).end).trim()).toBe("SELECT ';' FROM t");
        expect(statementBounds(sql, sql.length)).toEqual({ start: sql.lastIndexOf(';') + 1, end: sql.length });
    });

    it('also ends SQL Server statements at GO lines, but not at GO in strings or names', () => {
        const sql = "SELECT a FROM t\nGO\nSELECT b, 'x\nGO\n', [GO] FROM u\n  go 2\nSELECT c";
        const around = (cursor: number) => {
            const bounds = statementBounds(sql, cursor, 'sqlsrv');
            return sql.slice(bounds.start, bounds.end).trim();
        };

        expect(around(sql.indexOf('a FROM'))).toBe('SELECT a FROM t');
        expect(around(sql.indexOf('FROM u'))).toBe("SELECT b, 'x\nGO\n', [GO] FROM u");
        expect(around(sql.length)).toBe('SELECT c');
        // Other engines do not know GO.
        expect(statementBounds(sql, sql.indexOf('a FROM'), 'mysql').end).toBe(sql.length);
    });
});

describe('keywordsFor', () => {
    it('suggests T-SQL words for SQL Server', () => {
        expect(keywordsFor('sqlsrv')).toEqual(expect.arrayContaining(['TOP', 'NVARCHAR', 'IDENTITY', 'GO', 'MERGE', 'OFFSET', 'FETCH NEXT']));
        expect(keywordsFor('mysql')).not.toContain('NVARCHAR');
    });
});

describe('tableReferences', () => {
    it('reads tables and aliases from FROM lists and joins', () => {
        const refs = tableReferences(
            'SELECT * FROM shop.orders o, customers AS c JOIN `order items` oi ON oi.order_id = o.id LEFT JOIN products WHERE 1',
        );

        expect(refs).toEqual([
            { schema: 'shop', name: 'orders', alias: 'o' },
            { schema: null, name: 'customers', alias: 'c' },
            { schema: null, name: 'order items', alias: 'oi' },
            { schema: null, name: 'products', alias: null },
        ]);
    });

    it('reads UPDATE and INSERT targets without taking keywords as aliases', () => {
        expect(tableReferences('UPDATE users SET a = 1')).toEqual([{ schema: null, name: 'users', alias: null }]);
        expect(tableReferences('INSERT INTO "Log" VALUES (1)')).toEqual([{ schema: null, name: 'Log', alias: null }]);
    });

    it('ignores table names inside strings', () => {
        expect(tableReferences("SELECT 'from fake' FROM real_table")).toEqual([{ schema: null, name: 'real_table', alias: null }]);
    });
});

describe('completionContext', () => {
    it.each([
        ['SELECT * FROM ', { kind: 'table' }],
        ['SELECT * FROM us', { kind: 'table' }],
        ['SELECT * FROM users u, ord', { kind: 'table' }],
        ['SELECT * FROM a JOIN ', { kind: 'table' }],
        ['INSERT INTO ', { kind: 'table' }],
        ['SELECT u.', { kind: 'member', qualifier: 'u' }],
        ['SELECT `my table`.na', { kind: 'member', qualifier: 'my table' }],
        ['SELECT * FROM users WHERE ', { kind: 'any' }],
        ['SELECT * FROM users ORDER BY name DESC', { kind: 'any' }],
        ["SELECT 'FROM ", { kind: 'any' }],
    ])('%s', (text, expected) => {
        expect(completionContext(text)).toEqual(expected);
    });
});

describe('errorLineInStatement', () => {
    it('reads MySQL and PostgreSQL line references', () => {
        expect(errorLineInStatement("You have an error in your SQL syntax; check the manual near 'FORM t' at line 2")).toBe(2);
        expect(errorLineInStatement('syntax error at or near "FORM"\nLINE 3: FORM t\n        ^')).toBe(3);
        expect(errorLineInStatement('no such table: t')).toBeNull();
    });
});

describe('quoteIdentifier', () => {
    it('quotes only when needed, per engine', () => {
        expect(quoteIdentifier('users', 'mysql')).toBe('users');
        expect(quoteIdentifier('order items', 'mysql')).toBe('`order items`');
        expect(quoteIdentifier('Users', 'postgresql')).toBe('"Users"');
        expect(quoteIdentifier('order', 'sqlite')).toBe('"order"');
    });
});

describe('engine mapping', () => {
    // Connection profiles carry DatabaseType values: PostgreSQL is "pgsql", SQL Server "sqlsrv".
    it('maps the connection types the server sends', () => {
        expect(languageFor('pgsql')).toBe('pgsql');
        expect(formatterLanguage('pgsql')).toBe('postgresql');
        expect(formatterLanguage('sqlsrv')).toBe('transactsql');
        expect(keywordsFor('pgsql')).toContain('RETURNING');
        expect(quoteIdentifier('Users', 'pgsql')).toBe('"Users"');
        expect(quoteIdentifier('order items', 'sqlsrv')).toBe('[order items]');
    });
});
