<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DatabaseType;
use App\Models\ConnectionProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConnectionProfile>
 */
class ConnectionProfileFactory extends Factory
{
    protected $model = ConnectionProfile::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->unique()->words(2, true),
            'type' => DatabaseType::MySQL,
            'host' => 'db.example.com',
            'port' => 3306,
            'username' => 'app',
            'database' => 'shop',
            'ssl_mode' => 'prefer',
            'connect_timeout' => 5,
            'query_timeout' => 30,
        ];
    }

    public function withPassword(string $password): static
    {
        return $this->afterMaking(static fn (ConnectionProfile $profile) => $profile->setPassword($password));
    }

    public function sqlite(string $file): static
    {
        return $this->state([
            'type' => DatabaseType::SQLite,
            'host' => null,
            'port' => null,
            'username' => null,
            'database' => null,
            'file_path' => $file,
            'ssl_mode' => 'disable',
        ]);
    }
}
