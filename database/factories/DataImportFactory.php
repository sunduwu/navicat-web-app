<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ImportFormat;
use App\Enums\ImportStatus;
use App\Models\ConnectionProfile;
use App\Models\DataImport;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DataImport>
 */
class DataImportFactory extends Factory
{
    protected $model = DataImport::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'connection_profile_id' => static fn (array $attributes) => ConnectionProfile::factory()->state(['user_id' => $attributes['user_id']]),
            'connection_name' => 'Shop',
            'name' => 'orders.csv',
            'format' => ImportFormat::Csv,
            'target' => ['database' => 'shop', 'schema' => null, 'table' => 'orders'],
            'status' => ImportStatus::Uploading,
            'file_bytes' => 10,
        ];
    }
}
