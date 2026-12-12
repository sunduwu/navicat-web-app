<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Actions on a view, routine or trigger other than saving its definition.
 */
enum ObjectAction: string
{
    case Rename = 'rename';
    case Drop = 'drop';
    case Enable = 'enable';
    case Disable = 'disable';
    case Refresh = 'refresh';
}
