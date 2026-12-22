<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\DatabaseType;
use App\Services\Database\EngineCatalog;
use Tests\TestCase;

class EngineCatalogMonitorTest extends TestCase
{
    public function test_every_engine_but_sqlite_can_be_monitored(): void
    {
        $catalog = $this->app->make(EngineCatalog::class);

        foreach (DatabaseType::cases() as $type) {
            $this->assertSame(
                $type === DatabaseType::SQLite
                    ? ['available' => false, 'reason' => 'SQLite has no server to monitor.']
                    : ['available' => true, 'reason' => null],
                $catalog->describe($type)['monitor'],
                $type->value,
            );
        }
    }
}
