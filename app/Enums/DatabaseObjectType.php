<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Kinds of objects the explorer can show under a database/schema node.
 */
enum DatabaseObjectType: string
{
    case Table = 'table';
    case View = 'view';
    case MaterializedView = 'materialized_view';
    case Procedure = 'procedure';
    case Function = 'function';
    case Trigger = 'trigger';
    case Event = 'event';
    case Sequence = 'sequence';
    case Package = 'package';

    public function pluralLabel(): string
    {
        return match ($this) {
            self::Table => 'Tables',
            self::View => 'Views',
            self::MaterializedView => 'Materialized Views',
            self::Procedure => 'Procedures',
            self::Function => 'Functions',
            self::Trigger => 'Triggers',
            self::Event => 'Events',
            self::Sequence => 'Sequences',
            self::Package => 'Packages',
        };
    }
}
