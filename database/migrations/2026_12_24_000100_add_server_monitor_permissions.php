<?php

declare(strict_types=1);

use App\Services\Access\RolePermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Phase 9C: the server monitor permissions, for the roles that have them by default. The
 * map is edited by administrators, so nothing else in it changes.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['server.monitor', 'server.kill'];

    public function up(): void
    {
        foreach (['admin', 'dba'] as $role) {
            foreach (self::PERMISSIONS as $permission) {
                DB::table('role_permissions')->insertOrIgnore(['role' => $role, 'permission' => $permission]);
            }
        }

        $this->forgetCache();
    }

    public function down(): void
    {
        DB::table('role_permissions')->whereIn('permission', self::PERMISSIONS)->delete();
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
