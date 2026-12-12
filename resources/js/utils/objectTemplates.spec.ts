import { describe, expect, it } from 'vitest';
import type { ObjectKind } from '@/types/objects';
import { objectTemplate, templateKinds } from '@/utils/objectTemplates';

const location = { database: 'shop', schema: 'sales', table: 'orders' };

describe('objectTemplate', () => {
    it.each<[string, ObjectKind, RegExp]>([
        ['mysql', 'view', /^CREATE VIEW `shop`\.`new_view` AS\n/],
        ['mariadb', 'procedure', /^CREATE PROCEDURE `shop`\.`new_procedure`\(/],
        ['mysql', 'function', /^CREATE FUNCTION `shop`\.`new_function`\(/],
        ['mysql', 'trigger', /^CREATE TRIGGER `shop`\.`new_trigger` BEFORE INSERT ON `shop`\.`orders`\n/],
        ['pgsql', 'view', /^CREATE VIEW "sales"\."new_view" AS\n/],
        ['pgsql', 'materialized_view', /^CREATE MATERIALIZED VIEW "sales"\."new_materialized_view" AS\n/],
        ['pgsql', 'procedure', /^CREATE PROCEDURE "sales"\."new_procedure"\(/],
        ['pgsql', 'function', /^CREATE FUNCTION "sales"\."new_function"\(/],
        ['pgsql', 'trigger', /^CREATE TRIGGER "new_trigger"\nBEFORE INSERT ON "sales"\."orders"\n/],
        ['sqlite', 'view', /^CREATE VIEW "new_view" AS\n/],
        ['sqlite', 'trigger', /^CREATE TRIGGER "new_trigger" AFTER INSERT ON "orders"\n/],
    ])('%s %s starts with its CREATE head on the location', (engine, kind, head) => {
        const sql = objectTemplate(engine, kind, location);

        expect(sql).toMatch(head);
        // One statement: no DELIMITER lines, nothing after the end.
        expect(sql).not.toMatch(/DELIMITER/i);
    });

    it('postgresql defaults to the public schema', () => {
        expect(objectTemplate('pgsql', 'view', { database: 'shop', schema: null, table: null })).toMatch(/^CREATE VIEW "public"\."new_view"/);
    });

    it('a trigger without a table gets a placeholder table', () => {
        expect(objectTemplate('mysql', 'trigger', { database: 'shop', schema: null, table: null })).toContain('ON `shop`.`table_name`');
    });

    it('quotes identifiers that contain quotes', () => {
        expect(objectTemplate('mysql', 'view', { database: 'sh`op', schema: null, table: null })).toMatch(/^CREATE VIEW `sh``op`\./);
        expect(objectTemplate('pgsql', 'trigger', { database: 'x', schema: 'a"b', table: 'o"r' })).toContain('ON "a""b"."o""r"');
    });

    it('offers only the kinds each engine has', () => {
        expect(templateKinds('sqlite')).toEqual(['view', 'trigger']);
        expect(templateKinds('mysql')).toEqual(['view', 'procedure', 'function', 'trigger']);
        expect(templateKinds('pgsql')).toEqual(['view', 'materialized_view', 'procedure', 'function', 'trigger']);
        expect(() => objectTemplate('sqlite', 'procedure', location)).toThrow();
    });
});
