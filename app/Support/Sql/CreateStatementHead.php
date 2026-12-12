<?php

declare(strict_types=1);

namespace App\Support\Sql;

use App\Enums\DatabaseObjectType;

/**
 * What a CREATE statement of a view, materialized view, procedure, function or trigger
 * creates: read from its head by CreateStatementParser.
 *
 * Offsets are byte offsets into $statement, the single statement as it will run (leading
 * comments, surrounding whitespace and a trailing delimiter removed).
 */
final readonly class CreateStatementHead
{
    /**
     * @param  ?string  $qualifier  Schema (PostgreSQL) or database (MySQL, SQLite) written before the name, unquoted.
     * @param  int  $nameStart  Start of the (qualified) name as written.
     * @param  int  $nameEnd  End (exclusive) of the (qualified) name as written.
     * @param  ?string  $definer  MySQL DEFINER as written ("`root`@`localhost`", "CURRENT_USER"), else null.
     */
    public function __construct(
        public string $statement,
        public DatabaseObjectType $kind,
        public ?string $qualifier,
        public string $name,
        public int $nameStart,
        public int $nameEnd,
        public bool $orReplace,
        public ?string $definer = null,
        public ?string $triggerTableQualifier = null,
        public ?string $triggerTable = null,
    ) {}

    /**
     * The statement with its object name replaced by another (already quoted) name.
     */
    public function withName(string $quotedName): string
    {
        return substr($this->statement, 0, $this->nameStart).$quotedName.substr($this->statement, $this->nameEnd);
    }
}
