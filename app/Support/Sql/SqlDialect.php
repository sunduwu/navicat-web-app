<?php

declare(strict_types=1);

namespace App\Support\Sql;

use App\Enums\DatabaseType;

/**
 * Lexical rules of one engine's SQL, as far as splitting a script into statements needs
 * them: quoting, comments, and the constructs whose bodies contain semicolons.
 */
final readonly class SqlDialect
{
    /**
     * @param  bool  $backtickIdentifiers  `name` (MySQL, SQLite).
     * @param  bool  $bracketIdentifiers  [name] (SQLite, SQL Server).
     * @param  bool  $hashComments  # comment (MySQL).
     * @param  bool  $dashCommentNeedsSpace  MySQL only treats "-- " (dash dash whitespace) as a comment.
     * @param  bool  $backslashEscapes  \' escapes inside '…' and "…" (MySQL default sql_mode).
     * @param  bool  $escapeStrings  E'…' strings with backslash escapes (PostgreSQL).
     * @param  bool  $dollarQuotes  $tag$…$tag$ strings (PostgreSQL).
     * @param  bool  $nestedBlockComments  /* /* … *\/ *\/ nests (PostgreSQL).
     * @param  bool  $delimiterCommand  The mysql client's "DELIMITER xx" lines.
     * @param  bool  $executableComments  /*! … *\/ and /*+ … *\/ are SQL, not comments (MySQL).
     * @param  list<string>  $compoundObjects  CREATE <object> statements whose BEGIN … END body contains semicolons.
     * @param  bool  $compoundNeedsAtomic  Only BEGIN ATOMIC opens a body (PostgreSQL SQL-standard bodies).
     * @param  bool  $anonymousBlocks  BEGIN NOT ATOMIC … END is a compound statement (MariaDB).
     * @param  bool  $goBatches  Batches end only at a line holding GO [count] (SQL Server, as in
     *                           sqlcmd and SSMS); semicolons do not split.
     * @param  bool  $transactSql  T-SQL heads: CREATE OR ALTER, PROC, ]] inside [name] (SQL Server).
     */
    public function __construct(
        public bool $backtickIdentifiers = false,
        public bool $bracketIdentifiers = false,
        public bool $hashComments = false,
        public bool $dashCommentNeedsSpace = false,
        public bool $backslashEscapes = false,
        public bool $escapeStrings = false,
        public bool $dollarQuotes = false,
        public bool $nestedBlockComments = false,
        public bool $delimiterCommand = false,
        public bool $executableComments = false,
        public array $compoundObjects = [],
        public bool $compoundNeedsAtomic = false,
        public bool $anonymousBlocks = false,
        public bool $goBatches = false,
        public bool $transactSql = false,
        // Oracle: q'[…]' quoting, and PL/SQL units (BEGIN, DECLARE, CREATE PROCEDURE…)
        // that keep their semicolons and end only at a line holding "/" (SQL*Plus rule).
        public bool $qQuotes = false,
        public bool $slashTerminatedUnits = false,
    ) {}

    public static function for(DatabaseType $type): self
    {
        return match ($type) {
            DatabaseType::MySQL, DatabaseType::MariaDB => new self(
                backtickIdentifiers: true,
                hashComments: true,
                dashCommentNeedsSpace: true,
                backslashEscapes: true,
                delimiterCommand: true,
                executableComments: true,
                compoundObjects: ['PROCEDURE', 'FUNCTION', 'TRIGGER', 'EVENT'],
                anonymousBlocks: true,
            ),
            DatabaseType::PostgreSQL, DatabaseType::CockroachDB => new self(
                escapeStrings: true,
                dollarQuotes: true,
                nestedBlockComments: true,
                compoundObjects: ['FUNCTION', 'PROCEDURE'],
                compoundNeedsAtomic: true,
            ),
            DatabaseType::SQLite => new self(
                backtickIdentifiers: true,
                bracketIdentifiers: true,
                compoundObjects: ['TRIGGER'],
            ),
            DatabaseType::SQLServer => new self(bracketIdentifiers: true, goBatches: true, transactSql: true),
            DatabaseType::Oracle => new self(
                compoundObjects: ['PROCEDURE', 'FUNCTION', 'PACKAGE', 'TRIGGER', 'TYPE'],
                qQuotes: true,
                slashTerminatedUnits: true,
            ),
        };
    }
}
