<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ExportFormat;
use App\Enums\ExportSourceKind;
use App\Enums\ExportStatus;
use App\Models\ConnectionProfile;
use App\Models\DataExport;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DataExport>
 */
class DataExportFactory extends Factory
{
    protected $model = DataExport::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'connection_profile_id' => static fn (array $attributes) => ConnectionProfile::factory()->state(['user_id' => $attributes['user_id']]),
            'connection_name' => 'Shop',
            'name' => 'orders',
            'format' => ExportFormat::Csv,
            'source_kind' => ExportSourceKind::Table,
            'source' => ['database' => 'shop', 'schema' => null, 'tables' => ['orders']],
            'options' => [],
            'status' => ExportStatus::Queued,
        ];
    }
}
