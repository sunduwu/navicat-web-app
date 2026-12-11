<?php

declare(strict_types=1);

namespace App\Data\Database\Schema;

/**
 * The statements a schema change runs, in order, with the preview's warnings.
 *
 * - `atomic`: the whole plan applies or nothing does (one transaction, or one
 *   statement on engines without transactional DDL).
 * - `rebuild`: SQLite recreates the table.
 *
 * The preview hands out hash(); apply refuses a plan whose hash differs, so the SQL
 * that runs is exactly the SQL that was shown.
 */
final readonly class SchemaChangePlan
{
    /**
     * @param  list<string>  $statements
     * @param  list<SchemaWarning>  $warnings
     */
    public function __construct(
        public array $statements,
        public array $warnings,
        public bool $atomic,
        public bool $rebuild = false,
    ) {}

    public function hash(): string
    {
        return hash('sha256', implode("\n", $this->statements));
    }

    public function isEmpty(): bool
    {
        return $this->statements === [];
    }

    public function destructive(): bool
    {
        foreach ($this->warnings as $warning) {
            if ($warning->destructive) {
                return true;
            }
        }

        return false;
    }
}
