<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Kinds of index in the table designer. The primary key is held on the table itself.
 */
enum IndexKind: string
{
    case Index = 'index';
    case Unique = 'unique';
}
