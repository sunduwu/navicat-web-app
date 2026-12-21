<?php

declare(strict_types=1);

namespace App\Drivers\Oracle;

use App\Enums\DatabaseType;
use App\Support\Sql\SqlDialect;
use App\Support\Sql\SqlSplitter;

/**
 * What kind of statement an Oracle statement is, from its first words (Phase 8C).
 *
 * Used for two things only: the read-only guard (spec §5), which sits on top of a
 * read-only transaction and the database's own permissions, and the notes the SQL editor
 * gives about Oracle's commit model (§4). It is not a parser and never decides alone that
 * something is safe.
 */
final class OracleStatementKind
{
    public const READ_ONLY_REFUSAL = 'Read-only mode runs SELECT statements only on Oracle.';

    private const DML = ['INSERT', 'UPDATE', 'DELETE', 'MERGE', 'LOCK'];

    private const DDL = ['CREATE', 'ALTER', 'DROP', 'TRUNCATE', 'RENAME', 'GRANT', 'REVOKE', 'COMMENT', 'AUDIT', 'NOAUDIT', 'ANALYZE', 'PURGE', 'FLASHBACK', 'ASSOCIATE', 'DISASSOCIATE'];

    private const PLSQL = ['BEGIN', 'DECLARE', 'CALL', 'EXEC', 'EXECUTE'];

    private const TRANSACTION = ['COMMIT', 'ROLLBACK', 'SAVEPOINT'];

    private const NAME = '("[^"]+"|[A-Za-z][A-Za-z0-9_$#]*)';

    /**
     * @return 'select'|'dml'|'ddl'|'plsql'|'transaction'|'other'
     */
    public static function of(string $sql): string
    {
        $words = self::splitter()->leadingWords($sql, 2);
        $first = $words[0] ?? '';

        return match (true) {
            // WITH FUNCTION / WITH PROCEDURE (12c) declares PL/SQL in the query: not a plain read.
            $first === 'WITH' && in_array($words[1] ?? '', ['FUNCTION', 'PROCEDURE'], true) => 'plsql',
            $first === 'SELECT', $first === 'WITH' => 'select',
            $first === 'ALTER' && ($words[1] ?? '') === 'SESSION' => 'other',
            in_array($first, self::DML, true) => 'dml',
            in_array($first, self::DDL, true) => 'ddl',
            in_array($first, self::PLSQL, true) => 'plsql',
            in_array($first, self::TRANSACTION, true), $first === 'SET' && ($words[1] ?? '') === 'TRANSACTION' => 'transaction',
            default => 'other',
        };
    }

    /**
     * Null when a statement may run in read-only mode, else the refusal.
     */
    public static function readOnlyRefusal(string $sql): ?string
    {
        return self::of($sql) === 'select' ? null : self::READ_ONLY_REFUSAL;
    }

    /**
     * The PL/SQL unit a CREATE statement makes (to read its compile errors), or null.
     * Unquoted names are upper-cased, as Oracle stores them.
     *
     * @return array{type: string, schema: string|null, name: string}|null
     */
    public static function createdUnit(string $sql): ?array
    {
        $pattern = '/^\s*CREATE\s+(?:OR\s+REPLACE\s+)?(?:(?:NON)?EDITIONABLE\s+)?(PROCEDURE|FUNCTION|PACKAGE\s+BODY|PACKAGE|TRIGGER|TYPE\s+BODY|TYPE)\s+(?:'.self::NAME.'\s*\.\s*)?'.self::NAME.'/i';

        if (preg_match($pattern, self::withoutLeadingComments($sql), $match) !== 1) {
            return null;
        }

        return [
            'type' => strtoupper((string) preg_replace('/\s+/', ' ', $match[1])),
            'schema' => $match[2] === '' ? null : self::storedName($match[2]),
            'name' => self::storedName($match[3]),
        ];
    }

    private static function storedName(string $name): string
    {
        return str_starts_with($name, '"') ? substr($name, 1, -1) : strtoupper($name);
    }

    private static function withoutLeadingComments(string $sql): string
    {
        do {
            $before = $sql;
            $sql = (string) preg_replace(['/^\s*--[^\n]*\n?/', '/^\s*\/\*.*?\*\//s'], '', $sql);
        } while ($sql !== $before);

        return $sql;
    }

    private static function splitter(): SqlSplitter
    {
        static $splitter = null;

        return $splitter ??= new SqlSplitter(SqlDialect::for(DatabaseType::Oracle));
    }
}
