<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Services\Backup\BackupTools;
use App\Services\Database\EngineCatalog;
use Tests\TestCase;

class EngineCatalogBackupTest extends TestCase
{
    public function test_engines_prop_carries_backup_availability(): void
    {
        $this->app->instance(BackupTools::class, new BackupTools([], static fn (): ?string => null));
        $this->app->forgetInstance(EngineCatalog::class);

        $engines = collect($this->app->make(EngineCatalog::class)->all())->keyBy('type');

        $this->assertSame(
            ['available' => false, 'reason' => 'pg_dump is not configured', 'tools' => [
                ['tool' => 'pg_dump', 'found' => false, 'version' => null],
                ['tool' => 'pg_restore', 'found' => false, 'version' => null],
            ]],
            $engines['pgsql']['backup'],
        );
        $this->assertFalse($engines['sqlsrv']['backup']['available']);
        $this->assertTrue($engines['sqlite']['backup']['available']);
    }
}
