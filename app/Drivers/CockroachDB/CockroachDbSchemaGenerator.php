<?php

declare(strict_types=1);

namespace App\Drivers\CockroachDB;

use App\Data\Database\Schema\SchemaWarning;
use App\Drivers\PostgreSQL\PostgreSqlSchemaGenerator;
use App\Exceptions\Database\SchemaChangeRejectedException;
use App\Services\Database\Schema\TableChanges;

/**
 * DDL for the CockroachDB table designer: PostgreSQL's, with what CockroachDB needs.
 *
 * - DDL is not transactional: plans run statement by statement, and a failure keeps the
 *   statements before it (the designer says so before applying).
 * - A primary key change is ALTER PRIMARY KEY USING COLUMNS (the old key stays as a
 *   unique index); a table always has a primary key.
 * - A type change runs as a schema-change job outside any transaction; it is refused
 *   together with any other change ("Apply the type change on its own"), so a failed
 *   conversion leaves nothing half-applied.
 */
final class CockroachDbSchemaGenerator extends PostgreSqlSchemaGenerator
{
    /** Exact text from the design: CockroachDB rewrites the column in a background job. */
    public const TYPE_CHANGE_ALONE = 'Apply the type change on its own';

    protected function atomic(): bool
    {
        return false;
    }

    protected function dropPrimaryKeyStatements(TableChanges $changes, string $table): array
    {
        if ($changes->primaryKey !== null && $changes->primaryKey['from'] !== [] && $changes->primaryKey['to'] === []) {
            throw new SchemaChangeRejectedException('CockroachDB tables always have a primary key: choose the new key columns instead of removing it.', 'unsupported_change');
        }

        return [];
    }

    protected function addPrimaryKeyStatements(TableChanges $changes, string $table, array &$warnings): array
    {
        if ($changes->primaryKey === null || $changes->primaryKey['to'] === []) {
            return [];
        }

        if ($changes->primaryKey['from'] !== []) {
            $warnings[] = new SchemaWarning('old_primary_key_kept', 'The old primary key columns keep a unique index; drop it afterwards if it is not needed.', false);
        }

        return [sprintf('ALTER TABLE %s ALTER PRIMARY KEY USING COLUMNS %s', $table, $this->columnList($changes->primaryKey['to']))];
    }

    protected function assertStatements(TableChanges $changes, array $statements): void
    {
        $typeChanges = 0;

        foreach ($changes->changedColumns as ['from' => $from, 'to' => $to]) {
            if ($this->normalizeType($from->type) !== $this->normalizeType($to->type) || $from->collation !== $to->collation) {
                $typeChanges++;
            }
        }

        if ($typeChanges > 0 && count($statements) > 1) {
            throw new SchemaChangeRejectedException(self::TYPE_CHANGE_ALONE, 'unsupported_change');
        }
    }
}
