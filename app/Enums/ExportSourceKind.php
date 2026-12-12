<?php

declare(strict_types=1);

namespace App\Enums;

enum ExportSourceKind: string
{
    /** One table or view, optionally filtered. */
    case Table = 'table';
    /** Chosen rows of one table, found by their key. */
    case Rows = 'rows';
    /** Several whole tables of one database or schema. */
    case Tables = 'tables';
    /** The result of one SQL statement. */
    case Query = 'query';
}
