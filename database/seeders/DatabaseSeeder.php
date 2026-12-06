<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Local development seed only. Production users are created with `php artisan app:create-user`.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('The development seeder must not run in production.');
        }

        $email = (string) config('dev.admin.email');
        $password = (string) config('dev.admin.password');

        if ($password === '') {
            $this->command->warn('DEV_ADMIN_PASSWORD is not set in .env — skipping the development admin account.');

            return;
        }

        $user = User::query()->firstOrNew(['email' => $email]);
        $user->fill(['name' => 'Development Admin', 'password' => $password]);
        $user->role = Role::SuperAdministrator;
        $user->is_active = true;
        $user->email_verified_at = now();
        $user->save();

        $this->command->info("Development admin ready: {$email} (password from DEV_ADMIN_PASSWORD).");
    }
}
