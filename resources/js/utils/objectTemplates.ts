import type { ObjectKind } from '@/types/objects';

/**
 * Starting statements for a new view, routine or trigger, one per engine. Each is a
 * single CREATE statement (the object editor accepts nothing else) placed in the
 * database or schema it is created from; the user edits names and bodies before saving.
 */

interface TemplateLocation {
    database: string;
    schema: string | null;
    table: string | null;
}

type Family = 'mysql' | 'postgresql' | 'sqlite';

/** Connection types (the server's DatabaseType values) by SQL family. */
function family(engine: string): Family {
    if (engine === 'mysql' || engine === 'mariadb') {
        return 'mysql';
    }

    if (engine === 'pgsql' || engine === 'cockroachdb') {
        return 'postgresql';
    }

    if (engine === 'sqlite') {
        return 'sqlite';
    }

    throw new Error(`The object editor has no templates for ${engine}.`);
}

/** The kinds an engine has templates (and objects) for. */
export function templateKinds(engine: string): ObjectKind[] {
    switch (family(engine)) {
        case 'mysql':
            return ['view', 'procedure', 'function', 'trigger'];
        case 'sqlite':
            return ['view', 'trigger'];
        default:
            return ['view', 'materialized_view', 'procedure', 'function', 'trigger'];
    }
}

const backtick = (name: string): string => `\`${name.replaceAll('`', '``')}\``;
const doubleQuote = (name: string): string => `"${name.replaceAll('"', '""')}"`;

function mysql(kind: ObjectKind, location: TemplateLocation): string {
    const name = (object: string): string => `${backtick(location.database)}.${backtick(object)}`;

    switch (kind) {
        case 'view':
            return `CREATE VIEW ${name('new_view')} AS\nSELECT 1 AS \`value\``;
        case 'procedure':
            return `CREATE PROCEDURE ${name('new_procedure')}(IN p_id INT)\nBEGIN\n    SELECT p_id AS \`id\`;\nEND`;
        case 'function':
            return `CREATE FUNCTION ${name('new_function')}(p_value INT) RETURNS INT\nDETERMINISTIC\nRETURN p_value * 2`;
        case 'trigger':
            return (
                `CREATE TRIGGER ${name('new_trigger')} BEFORE INSERT ON ${name(location.table ?? 'table_name')}\n` +
                'FOR EACH ROW\nBEGIN\n    -- For example: SET NEW.created_at = NOW();\nEND'
            );
        default:
            throw new Error(`MySQL has no ${kind}.`);
    }
}

function postgresql(kind: ObjectKind, location: TemplateLocation): string {
    const schema = location.schema ?? 'public';
    const name = (object: string): string => `${doubleQuote(schema)}.${doubleQuote(object)}`;

    switch (kind) {
        case 'view':
            return `CREATE VIEW ${name('new_view')} AS\nSELECT 1 AS value`;
        case 'materialized_view':
            return `CREATE MATERIALIZED VIEW ${name('new_materialized_view')} AS\nSELECT 1 AS value`;
        case 'procedure':
            return `CREATE PROCEDURE ${name('new_procedure')}(IN p_value integer)\nLANGUAGE plpgsql\nAS $$\nBEGIN\n    RAISE NOTICE 'value: %', p_value;\nEND;\n$$`;
        case 'function':
            return `CREATE FUNCTION ${name('new_function')}(p_value integer)\nRETURNS integer\nLANGUAGE sql\nAS $$\n    SELECT p_value * 2;\n$$`;
        case 'trigger':
            // The trigger function (RETURNS trigger) must exist; its name is a placeholder.
            return (
                `CREATE TRIGGER ${doubleQuote('new_trigger')}\nBEFORE INSERT ON ${name(location.table ?? 'table_name')}\n` +
                `FOR EACH ROW\nEXECUTE FUNCTION ${name('trigger_function')}()`
            );
    }
}

function sqlite(kind: ObjectKind, location: TemplateLocation): string {
    switch (kind) {
        case 'view':
            return `CREATE VIEW ${doubleQuote('new_view')} AS\nSELECT 1 AS value`;
        case 'trigger':
            return `CREATE TRIGGER ${doubleQuote('new_trigger')} AFTER INSERT ON ${doubleQuote(location.table ?? 'table_name')}\nBEGIN\n    SELECT 1;\nEND`;
        default:
            throw new Error(`SQLite has no ${kind}.`);
    }
}

export function objectTemplate(engine: string, kind: ObjectKind, location: TemplateLocation): string {
    switch (family(engine)) {
        case 'mysql':
            return mysql(kind, location);
        case 'sqlite':
            return sqlite(kind, location);
        default:
            return postgresql(kind, location);
    }
}
