<?php

declare(strict_types=1);

namespace Tests\Fixtures\Drivers;

use App\Enums\DatabaseType;

final class FakeSqliteDriver extends FakeDriver
{
    public function type(): DatabaseType
    {
        return DatabaseType::SQLite;
    }
}
