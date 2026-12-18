/**
 * Lightweight, editor-side SQL analysis for autocomplete and error positions. It is a
 * best-effort reading of the text around the cursor, not a parser: the server's
 * splitter (App\Support\Sql\SqlSplitter) decides what is actually executed.
 */

/** Engines whose identifiers are quoted with backticks rather than double quotes. */
const BACKTICK_ENGINES = new Set(['mysql', 'mariadb']);

/**
 * The engine names these helpers use. Connection profiles carry the server's
 * DatabaseType values, where PostgreSQL is "pgsql" and SQL Server "sqlsrv".
 */
function canonical(engine: string | null | undefined): string {
    switch (engine) {
        case 'pgsql':
            return 'postgresql';
        case 'sqlsrv':
            return 'sqlserver';
        default:
            return engine ?? '';
    }
}

/**
 * Replace the contents of string literals and comments with spaces (same length, so
 * offsets still line up). Quoted identifiers are kept: they name tables and columns.
 */
export function maskLiterals(text: string): string {
    let out = '';
    let i = 0;

    while (i < text.length) {
        const ch = text[i]!;
        const next = text[i + 1];

        if (ch === '-' && next === '-') {
            const end = text.indexOf('\n', i);
            const stop = end === -1 ? text.length : end;
            out += ' '.repeat(stop - i);
            i = stop;
        } else if (ch === '#') {
            // MySQL comment; elsewhere '#' is rare outside strings and harmless to mask.
            const end = text.indexOf('\n', i);
            const stop = end === -1 ? text.length : end;
            out += ' '.repeat(stop - i);
            i = stop;
        } else if (ch === '/' && next === '*') {
            const end = text.indexOf('*/', i + 2);
            const stop = end === -1 ? text.length : end + 2;
            out += text.slice(i, stop).replace(/[^\n]/g, ' ');
            i = stop;
        } else if (ch === "'") {
            let j = i + 1;

            while (j < text.length) {
                if (text[j] === '\\' && j + 1 < text.length) {
                    j += 2;
                } else if (text[j] === "'" && text[j + 1] === "'") {
                    j += 2;
                } else if (text[j] === "'") {
                    break;
                } else {
                    j++;
                }
            }

            const stop = Math.min(text.length, j + 1);
            const body = text.slice(i, stop);
            const closed = body.length >= 2 && body.endsWith("'");
            out += "'" + body.slice(1, closed ? -1 : undefined).replace(/[^\n]/g, ' ') + (closed ? "'" : '');
            i = stop;
        } else {
            out += ch;
            i++;
        }
    }

    return out;
}

/**
 * The start and end offsets of the statement around `offset`: split on top-level ';' and,
 * for SQL Server, also on lines that hold only GO [count] (its batch separator).
 */
export function statementBounds(text: string, offset: number, engine?: string | null): { start: number; end: number } {
    const masked = maskLiterals(text);
    // [start, end) of every separator, in text order.
    const separators: [number, number][] = [];

    for (let i = masked.indexOf(';'); i !== -1; i = masked.indexOf(';', i + 1)) {
        separators.push([i, i + 1]);
    }

    if (canonical(engine) === 'sqlserver') {
        for (const match of masked.matchAll(/^[ \t]*GO(?:[ \t]+\d+)?[ \t]*$/gim)) {
            separators.push([match.index, match.index + match[0].length]);
        }
    }

    let start = 0;
    let end = text.length;

    for (const [from, to] of separators) {
        if (from < offset && to <= offset) {
            start = Math.max(start, to);
        } else if (from >= offset) {
            end = Math.min(end, from);
        }
    }

    return { start, end };
}

const IDENT = String.raw`(?:\x60[^\x60]+\x60|"[^"]+"|\[[^\]]+\]|[A-Za-z_À-￿][\w$À-￿]*)`;

/** Unquote an identifier: `a`, "a" and [a] become a. */
export function unquoteIdentifier(raw: string): string {
    const first = raw[0];

    if ((first === '`' || first === '"') && raw.endsWith(first) && raw.length >= 2) {
        return raw.slice(1, -1);
    }

    if (first === '[' && raw.endsWith(']')) {
        return raw.slice(1, -1);
    }

    return raw;
}

/** Quote an identifier for the engine when it is not a plain lower-case-safe name. */
export function quoteIdentifier(name: string, engineType: string): string {
    const engine = canonical(engineType);
    const plain = BACKTICK_ENGINES.has(engine) ? /^[A-Za-z_][\w$]*$/ : /^[a-z_][a-z0-9_$]*$/;

    if (plain.test(name) && !RESERVED.has(name.toUpperCase())) {
        return name;
    }

    if (BACKTICK_ENGINES.has(engine)) {
        return '`' + name.replace(/`/g, '``') + '`';
    }

    if (engine === 'sqlserver') {
        return '[' + name.replace(/]/g, ']]') + ']';
    }

    return '"' + name.replace(/"/g, '""') + '"';
}

export interface TableReference {
    schema: string | null;
    name: string;
    alias: string | null;
}

/** Words that can follow a table reference and must not be read as its alias. */
const NOT_ALIAS = new Set([
    'WHERE', 'ON', 'USING', 'JOIN', 'INNER', 'LEFT', 'RIGHT', 'FULL', 'OUTER', 'CROSS', 'NATURAL', 'GROUP',
    'ORDER', 'HAVING', 'LIMIT', 'OFFSET', 'UNION', 'EXCEPT', 'INTERSECT', 'SET', 'VALUES', 'SELECT', 'WINDOW',
    'FOR', 'RETURNING', 'STRAIGHT_JOIN', 'LATERAL', 'FETCH', 'AS', 'DEFAULT', 'PARTITION', 'USE', 'FORCE', 'IGNORE',
]);

/**
 * Tables named in a statement (FROM lists, JOINs, UPDATE, INSERT INTO, DELETE FROM),
 * with their aliases.
 */
export function tableReferences(statement: string): TableReference[] {
    const masked = maskLiterals(statement);
    const references: TableReference[] = [];
    const seen = new Set<string>();
    const reference = String.raw`(${IDENT})(?:\s*\.\s*(${IDENT}))?(?:\s+(?:AS\s+)?(${IDENT}))?`;
    const head = new RegExp(String.raw`\b(?:FROM|JOIN|UPDATE|INTO)\s+` + reference, 'gi');
    const more = new RegExp(String.raw`^\s*,\s*` + reference, 'i');

    const add = (first: string, second: string | undefined, alias: string | undefined): void => {
        const schema = second !== undefined ? unquoteIdentifier(first) : null;
        const name = unquoteIdentifier(second ?? first);
        const cleanAlias = alias !== undefined && !NOT_ALIAS.has(alias.toUpperCase()) ? unquoteIdentifier(alias) : null;
        const key = `${schema ?? ''}.${name}.${cleanAlias ?? ''}`.toLowerCase();

        if (!seen.has(key) && !NOT_ALIAS.has(name.toUpperCase()) && name.toUpperCase() !== 'SELECT') {
            seen.add(key);
            references.push({ schema, name, alias: cleanAlias });
        }
    };

    for (const match of masked.matchAll(head)) {
        add(match[1]!, match[2], match[3]);

        // Comma-separated FROM lists: FROM a x, b y
        let rest = masked.slice((match.index ?? 0) + match[0].length);
        let next = more.exec(rest);

        while (next) {
            add(next[1]!, next[2], next[3]);
            rest = rest.slice(next[0].length);
            next = more.exec(rest);
        }
    }

    return references;
}

export type CompletionContext =
    /** After FROM, JOIN, UPDATE, INTO…: suggest tables. */
    | { kind: 'table' }
    /** After "name.": columns of that table or alias, or tables of that schema. */
    | { kind: 'member'; qualifier: string }
    | { kind: 'any' };

const TABLE_CONTEXT = new RegExp(
    String.raw`\b(?:FROM|JOIN|UPDATE|INTO|TABLE|DESCRIBE|TRUNCATE)\s+(?:${IDENT}(?:\s*\.\s*${IDENT})?(?:\s+(?:AS\s+)?${IDENT})?\s*,\s*)*[\w$\x60"\[]*$`,
    'i',
);
const MEMBER_CONTEXT = new RegExp(String.raw`(${IDENT})\s*\.\s*[\w$]*$`);

/** What to suggest at the end of `textBeforeCursor` (the current statement up to the cursor). */
export function completionContext(textBeforeCursor: string): CompletionContext {
    const masked = maskLiterals(textBeforeCursor);
    const member = MEMBER_CONTEXT.exec(masked);

    if (member) {
        return { kind: 'member', qualifier: unquoteIdentifier(member[1]!) };
    }

    if (TABLE_CONTEXT.test(masked)) {
        return { kind: 'table' };
    }

    return { kind: 'any' };
}

/**
 * The line (1-based, within the statement) an engine error points at, from messages such
 * as MySQL's "… at line 3" or PostgreSQL's "LINE 3: …". Null when the message has none.
 */
export function errorLineInStatement(message: string): number | null {
    const match = /\bat line (\d+)\b/i.exec(message) ?? /^LINE (\d+):/m.exec(message);
    const line = match ? Number(match[1]) : NaN;

    return Number.isInteger(line) && line > 0 ? line : null;
}

const COMMON_KEYWORDS = [
    'SELECT', 'FROM', 'WHERE', 'AND', 'OR', 'NOT', 'NULL', 'IS', 'IN', 'EXISTS', 'BETWEEN', 'LIKE', 'AS', 'DISTINCT',
    'INSERT', 'INTO', 'VALUES', 'UPDATE', 'SET', 'DELETE', 'CREATE', 'ALTER', 'DROP', 'TRUNCATE', 'TABLE', 'VIEW',
    'INDEX', 'UNIQUE', 'PRIMARY', 'KEY', 'FOREIGN', 'REFERENCES', 'CONSTRAINT', 'DEFAULT', 'CHECK', 'COLUMN',
    'ADD', 'RENAME', 'TO', 'JOIN', 'INNER', 'LEFT', 'RIGHT', 'FULL', 'OUTER', 'CROSS', 'ON', 'USING', 'GROUP BY',
    'ORDER BY', 'HAVING', 'LIMIT', 'OFFSET', 'UNION', 'UNION ALL', 'EXCEPT', 'INTERSECT', 'CASE', 'WHEN', 'THEN',
    'ELSE', 'END', 'ASC', 'DESC', 'WITH', 'RECURSIVE', 'BEGIN', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'TRANSACTION',
    'EXPLAIN', 'TRIGGER', 'PROCEDURE', 'FUNCTION', 'RETURNS', 'IF', 'TRUE', 'FALSE', 'COUNT', 'SUM', 'AVG', 'MIN',
    'MAX', 'COALESCE', 'NULLIF', 'CAST', 'OVER', 'PARTITION BY', 'ROW_NUMBER', 'RANK', 'GRANT', 'REVOKE',
];

const ENGINE_KEYWORDS: Record<string, string[]> = {
    mysql: [
        'SHOW', 'DATABASES', 'TABLES', 'COLUMNS', 'PROCESSLIST', 'VARIABLES', 'STATUS', 'USE', 'DESCRIBE', 'DELIMITER',
        'AUTO_INCREMENT', 'ENGINE', 'CHARSET', 'COLLATE', 'UNSIGNED', 'ON DUPLICATE KEY UPDATE', 'REPLACE', 'IGNORE',
        'CALL', 'DECLARE', 'HANDLER', 'LOOP', 'REPEAT', 'WHILE', 'LEAVE', 'ITERATE', 'IFNULL', 'GROUP_CONCAT',
        'NOW', 'CURDATE', 'DATE_FORMAT', 'CONCAT', 'START TRANSACTION', 'LOCK TABLES', 'UNLOCK TABLES', 'OPTIMIZE',
        'ANALYZE', 'INT', 'BIGINT', 'VARCHAR', 'TEXT', 'DATETIME', 'TIMESTAMP', 'DECIMAL', 'TINYINT', 'JSON', 'ENUM',
    ],
    postgresql: [
        'RETURNING', 'ILIKE', 'SIMILAR TO', 'SERIAL', 'BIGSERIAL', 'GENERATED', 'IDENTITY', 'SCHEMA', 'SEQUENCE',
        'MATERIALIZED', 'REFRESH', 'VACUUM', 'ANALYZE', 'LATERAL', 'FILTER', 'DO', 'LANGUAGE', 'PLPGSQL', 'ON CONFLICT',
        'DO NOTHING', 'DO UPDATE', 'NOW', 'STRING_AGG', 'ARRAY_AGG', 'JSONB', 'JSON', 'TEXT', 'INTEGER', 'BIGINT',
        'NUMERIC', 'BOOLEAN', 'TIMESTAMPTZ', 'UUID', 'INTERVAL', 'SET search_path', 'SHOW', 'START TRANSACTION',
    ],
    sqlserver: [
        'TOP', 'GO', 'NVARCHAR', 'NCHAR', 'VARCHAR(MAX)', 'NVARCHAR(MAX)', 'DATETIME2', 'DATETIMEOFFSET', 'SMALLDATETIME',
        'UNIQUEIDENTIFIER', 'BIT', 'MONEY', 'ROWVERSION', 'IDENTITY', 'OFFSET', 'FETCH NEXT', 'ROWS ONLY', 'MERGE', 'OUTPUT',
        'WITH (NOLOCK)', 'CROSS APPLY', 'OUTER APPLY', 'PIVOT', 'UNPIVOT', 'EXEC', 'EXECUTE', 'DECLARE', 'SET NOCOUNT ON',
        'BEGIN TRY', 'END TRY', 'BEGIN CATCH', 'END CATCH', 'THROW', 'RAISERROR', 'PRINT', 'CREATE OR ALTER', 'GETDATE()',
        'SYSDATETIME()', 'NEWID()', 'ISNULL', 'COALESCE', 'IIF', 'TRY_CAST', 'TRY_CONVERT', 'CONVERT', 'STRING_AGG',
        'SCOPE_IDENTITY()', '@@ROWCOUNT', '@@TRANCOUNT', 'NOCOUNT', 'IDENTITY_INSERT', 'CLUSTERED', 'NONCLUSTERED', 'INCLUDE',
    ],
    sqlite: [
        'PRAGMA', 'AUTOINCREMENT', 'WITHOUT ROWID', 'GLOB', 'REPLACE', 'IFNULL', 'INTEGER', 'TEXT', 'REAL', 'BLOB',
        'VACUUM', 'ANALYZE', 'ON CONFLICT', 'RETURNING', 'STRICT',
    ],
};

ENGINE_KEYWORDS.mariadb = ENGINE_KEYWORDS.mysql!;
ENGINE_KEYWORDS.cockroachdb = ENGINE_KEYWORDS.postgresql!;

/** Keywords suggested for an engine. */
export function keywordsFor(engine: string): string[] {
    return [...new Set([...COMMON_KEYWORDS, ...(ENGINE_KEYWORDS[canonical(engine)] ?? [])])];
}

/** Reserved words that must be quoted when used as identifiers. */
const RESERVED = new Set([
    'SELECT', 'FROM', 'WHERE', 'ORDER', 'GROUP', 'TABLE', 'USER', 'KEY', 'INDEX', 'DEFAULT', 'CHECK', 'COLUMN', 'LIMIT',
    'ALL', 'AND', 'OR', 'NOT', 'NULL', 'AS', 'ON', 'IN', 'IS', 'BY', 'TO', 'INTO', 'JOIN', 'CASE', 'WHEN', 'END',
]);

/** Monaco language id for an engine. */
export function languageFor(engine: string | null | undefined): 'mysql' | 'pgsql' | 'sql' {
    if (engine === 'mysql' || engine === 'mariadb') {
        return 'mysql';
    }

    if (canonical(engine) === 'postgresql' || engine === 'cockroachdb') {
        return 'pgsql';
    }

    return 'sql';
}

/** sql-formatter dialect for an engine. */
export function formatterLanguage(
    engine: string | null | undefined,
): 'mysql' | 'mariadb' | 'postgresql' | 'sqlite' | 'transactsql' | 'plsql' | 'sql' {
    switch (canonical(engine)) {
        case 'mysql':
            return 'mysql';
        case 'mariadb':
            return 'mariadb';
        case 'postgresql':
        case 'cockroachdb':
            return 'postgresql';
        case 'sqlite':
            return 'sqlite';
        case 'sqlserver':
            return 'transactsql';
        case 'oracle':
            return 'plsql';
        default:
            return 'sql';
    }
}
