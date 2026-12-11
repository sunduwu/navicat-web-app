<?php

declare(strict_types=1);

namespace App\Enums;

enum RowChangeType: string
{
    case Insert = 'insert';
    case Update = 'update';
    case Delete = 'delete';
}
