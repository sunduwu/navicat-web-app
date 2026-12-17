<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Data\Import\ImportLimits;
use App\Enums\Role;
use App\Models\DataImport;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\Storage;
use Psr\Log\NullLogger;
use Tests\Feature\Exports\ExportTestCase;

/**
 * Imports against the scripted fake driver and a temporary imports disk. Real engines:
 * tests/Integration/Imports.
 */
abstract class ImportTestCase extends ExportTestCase
{
    /** @var list<array{string, array<string, mixed>}> Audit entries, when recorded. */
    protected array $audit = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('imports');
        $this->importLimits();
        $this->user->forceFill(['role' => Role::DatabaseAdministrator])->save();
    }

    protected function importLimits(mixed ...$limits): void
    {
        $this->app->instance(ImportLimits::class, new ImportLimits(...$limits + ['minFreeBytes' => 1]));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function import(array $attributes = []): DataImport
    {
        return DataImport::factory()->create($attributes + [
            'user_id' => $this->user->id,
            'connection_profile_id' => $this->profile->id,
        ]);
    }

    protected function recordAudit(): void
    {
        $logger = new class($this->audit) extends NullLogger
        {
            /**
             * @param  list<array{string, array<string, mixed>}>  $entries
             */
            public function __construct(private array &$entries) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->entries[] = [(string) $message, $context];
            }
        };
        $this->app->instance(AuditLogger::class, new AuditLogger($logger, null));
    }

    /**
     * @return array<string, mixed>
     */
    protected function audited(string $action): array
    {
        foreach ($this->audit as [$name, $context]) {
            if ($name === $action) {
                return $context;
            }
        }

        $this->fail("No {$action} entry was audited.");
    }

    /**
     * @return list<string>
     */
    protected function importFiles(): array
    {
        return array_values(array_map('strval', Storage::disk('imports')->allFiles()));
    }
}
