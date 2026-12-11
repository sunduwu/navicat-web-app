<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/**
 * A schema change that cannot be carried out as asked. Nothing was changed.
 *
 * Reasons: invalid_definition, rename_conflict, unsupported_change, rebuild_refused,
 * schema_stale, preview_mismatch, referenced_table.
 */
class SchemaChangeRejectedException extends DataRequestRejectedException
{
    public function __construct(string $message, string $reason = 'invalid_definition')
    {
        parent::__construct($message, $reason);
    }
}
