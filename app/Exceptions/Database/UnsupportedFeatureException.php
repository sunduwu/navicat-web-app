<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

use App\Enums\DatabaseType;
use App\Enums\DriverFeature;

/**
 * The engine (or this application version) does not support the requested operation.
 */
class UnsupportedFeatureException extends DatabaseDriverException
{
    public static function feature(DatabaseType $type, DriverFeature $feature): self
    {
        return new self(sprintf('%s does not support %s.', $type->label(), str_replace('_', ' ', $feature->value)));
    }

    public static function notYetAvailable(string $feature, int $phase): self
    {
        return new self(sprintf('%s is not available yet (planned for Phase %d).', $feature, $phase));
    }

    public function errorCode(): string
    {
        return 'unsupported';
    }
}
