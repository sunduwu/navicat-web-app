<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Services\Access\RolePermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9A: role permissions become editable. Seeded from the fixed map so nothing changes
 * for existing users. The Super Administrator is never stored (it always has everything).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('role_permissions', function (Blueprint $table): void {
            $table->string('role', 32);
            $table->string('permission', 64);
            $table->primary(['role', 'permission']);
        });

        foreach (Role::cases() as $role) {
            if ($role === Role::SuperAdministrator) {
                continue;
            }
            foreach ($role->defaultPermissions() as $permission) {
                DB::table('role_permissions')->insert(['role' => $role->value, 'permission' => $permission->value]);
            }
        }

        $this->forgetCache();
    }

    public function down(): void
    {
        Schema::dropIfExists('role_permissions');
        $this->forgetCache();
    }

    private function forgetCache(): void
    {
        try {
            Cache::forget(RolePermissions::CACHE_KEY);
        } catch (Throwable) {
            // A cache store that is not reachable during migration holds no stale map either.
        }
    }
};
