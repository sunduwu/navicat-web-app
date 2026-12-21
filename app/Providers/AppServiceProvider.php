<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\Permission;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Access\ConnectionAccess;
use App\Services\Access\RolePermissions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped, not a singleton: queue workers (and Octane) reset scoped instances between
        // jobs and requests, so a matrix saved elsewhere is read again from the cache.
        $this->app->scoped(RolePermissions::class);
    }

    public function boot(): void
    {
        $this->configureModels();
        $this->configureSecurity();
        $this->registerGates();
    }

    private function configureModels(): void
    {
        // Surface N+1 queries, silently discarded attributes and missing attributes early.
        Model::shouldBeStrict(! $this->app->isProduction());
    }

    private function configureSecurity(): void
    {
        if ((bool) config('security.force_https')) {
            URL::forceScheme('https');
        }

        Password::defaults(fn (): Password => $this->app->isProduction()
            ? Password::min(12)->mixedCase()->numbers()->symbols()->uncompromised()
            : Password::min(8));
    }

    /**
     * One Gate ability per Permission case. Inactive users are denied everything. With a
     * connection argument the ability is checked on that connection (owner or share).
     */
    private function registerGates(): void
    {
        foreach (Permission::cases() as $permission) {
            Gate::define($permission->value, fn (User $user, ?ConnectionProfile $connection = null): bool => $connection === null
                ? $user->hasPermission($permission)
                : $this->app->make(ConnectionAccess::class)->allows($user, $connection, $permission));
        }
    }
}
