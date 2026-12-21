<?php

declare(strict_types=1);

namespace Tests\Fixtures\Drivers;

use App\Data\Database\DriverCapabilities;
use App\Enums\DatabaseType;
use App\Enums\DriverFeature;

/**
 * Stands in for OracleDriver where no server exists: it advertises the same core-only
 * features, so the app's capability checks behave as they will for Oracle.
 */
final class FakeOracleDriver extends FakeDriver
{
    public function type(): DatabaseType
    {
        return DatabaseType::Oracle;
    }

    public function capabilities(): DriverCapabilities
    {
        return new DriverCapabilities([DriverFeature::Schemas, DriverFeature::Transactions, DriverFeature::Savepoints, DriverFeature::RecordEditing]);
    }
}
