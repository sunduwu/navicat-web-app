<?php

declare(strict_types=1);

namespace App\Enums;

enum SqlExportContent: string
{
    case StructureAndData = 'structure_and_data';
    case Data = 'data';
    case Structure = 'structure';

    public function hasStructure(): bool
    {
        return $this !== self::Data;
    }

    public function hasData(): bool
    {
        return $this !== self::Structure;
    }
}
