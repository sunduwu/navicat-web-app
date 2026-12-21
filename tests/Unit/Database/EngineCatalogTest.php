<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Enums\DatabaseType;
use App\Services\Database\DriverRegistry;
use App\Services\Database\EngineCatalog;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Drivers\FakeSqliteDriver;
use Tests\Fixtures\System\CallbackExtensionInspector;

class EngineCatalogTest extends TestCase
{
    public function test_engines_without_drivers_are_unavailable(): void
    {
        $catalog = new EngineCatalog(new DriverRegistry(new Container), new CallbackExtensionInspector(static fn (): bool => true));

        foreach ($catalog->all() as $engine) {
            $this->assertFalse($engine['driverRegistered']);
            $this->assertFalse($engine['available'], $engine['type']);
        }

        $this->assertCount(count(DatabaseType::cases()), $catalog->all());
    }

    public function test_engine_is_available_only_with_driver_and_extension(): void
    {
        $registry = new DriverRegistry(new Container);
        $registry->register(DatabaseType::SQLite, FakeSqliteDriver::class);

        $withExtension = new EngineCatalog($registry, new CallbackExtensionInspector(static fn (string $ext): bool => $ext === 'pdo_sqlite'));
        $withoutExtension = new EngineCatalog($registry, new CallbackExtensionInspector(static fn (): bool => false));

        $this->assertTrue($withExtension->describe(DatabaseType::SQLite)['available']);
        $this->assertFalse($withoutExtension->describe(DatabaseType::SQLite)['available']);
        $this->assertTrue($withoutExtension->describe(DatabaseType::SQLite)['driverRegistered']);
    }

    public function test_description_contains_engine_characteristics(): void
    {
        $catalog = new EngineCatalog(new DriverRegistry(new Container), new CallbackExtensionInspector(static fn (): bool => false));

        $pgsql = $catalog->describe(DatabaseType::PostgreSQL);

        $this->assertSame('PostgreSQL', $pgsql['label']);
        $this->assertSame(5432, $pgsql['defaultPort']);
        $this->assertTrue($pgsql['supportsSchemas']);
        $this->assertSame('pdo_pgsql', $pgsql['requiredExtension']);
        $this->assertContains('Materialized Views', array_column($pgsql['objectTypes'], 'label'));

        $sqlite = $catalog->describe(DatabaseType::SQLite);
        $this->assertNull($sqlite['defaultPort']);
        $this->assertTrue($sqlite['fileBased']);
        $this->assertNotContains('Procedures', array_column($sqlite['objectTypes'], 'label'));
    }

    public function test_oracle_needs_pdo_oci_offers_no_tls_and_is_marked_untested(): void
    {
        $catalog = new EngineCatalog(new DriverRegistry(new Container), new CallbackExtensionInspector(static fn (): bool => false));

        $oracle = $catalog->describe(DatabaseType::Oracle);
        $this->assertSame('pdo_oci', $oracle['requiredExtension']);
        $this->assertSame(['disable'], $oracle['sslModes']);
        $this->assertFalse($oracle['verified']);

        foreach (DatabaseType::cases() as $type) {
            if ($type !== DatabaseType::Oracle) {
                $this->assertTrue($catalog->describe($type)['verified'], $type->value);
            }
        }
    }

    public function test_oracle_names_its_closed_features_and_offers_no_query_export(): void
    {
        $catalog = new EngineCatalog(new DriverRegistry(new Container), new CallbackExtensionInspector(static fn (): bool => true));

        $oracle = $catalog->describe(DatabaseType::Oracle);
        $this->assertSame(['designer', 'objectEditor', 'export', 'import'], $oracle['closedFeatures']);
        $this->assertFalse($oracle['queryExport']);

        foreach (DatabaseType::cases() as $type) {
            if ($type !== DatabaseType::Oracle) {
                $this->assertSame([], $catalog->describe($type)['closedFeatures'], $type->value);
            }
        }
    }

    public function test_ssh_is_offered_for_network_engines_when_the_client_is_there(): void
    {
        $registry = new DriverRegistry(new Container);
        $with = new EngineCatalog($registry, new CallbackExtensionInspector(static fn (): bool => true), sshAvailable: true);
        $without = new EngineCatalog($registry, new CallbackExtensionInspector(static fn (): bool => true));

        $this->assertTrue($with->describe(DatabaseType::PostgreSQL)['ssh']);
        $this->assertFalse($with->describe(DatabaseType::SQLite)['ssh'], 'never for a file');
        $this->assertFalse($without->describe(DatabaseType::PostgreSQL)['ssh']);
    }
}
