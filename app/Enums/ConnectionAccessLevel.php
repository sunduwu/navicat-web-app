<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How a user reaches a saved connection (Phase 9A): as its owner, or through a share.
 */
enum ConnectionAccessLevel: string
{
    case Owner = 'owner';
    case Write = 'write';
    case Read = 'read';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::Write => 'Read-write',
            self::Read => 'Read-only',
        };
    }
}
