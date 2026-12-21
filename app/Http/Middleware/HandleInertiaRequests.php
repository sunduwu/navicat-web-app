<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Data\Database\Editor\EditorLimits;
use App\Enums\Permission;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * @var string
     */
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Props shared with every page. Only non-sensitive, explicitly whitelisted
     * fields are exposed — never pass a full model to the browser.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        /** @var User|null $user */
        $user = $request->user();

        return [
            ...parent::share($request),
            'app' => [
                'name' => config('app.name'),
                'version' => config('app.version'),
                'environment' => app()->environment(),
            ],
            'auth' => [
                'user' => $user === null ? null : [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role->value,
                    'roleLabel' => $user->role->label(),
                    // Phase 9A: a password typed by an administrator must be changed first.
                    'mustChangePassword' => $user->must_change_password,
                    'passwordResetByAdmin' => $user->must_change_password && $user->password_reset_at !== null,
                ],
                'permissions' => $user === null ? [] : array_values(array_map(
                    static fn (Permission $permission): string => $permission->value,
                    array_filter(Permission::cases(), $user->hasPermission(...)),
                )),
            ],
            // SQL editor limits (the server enforces them; the client uses them for its controls).
            'editor' => fn (): array => [
                'defaultMaxRows' => max(1, (int) config('database-connections.results.default_max_rows', 1000)),
                'hardMaxRows' => max(1, (int) config('database-connections.results.hard_max_rows', 50000)),
                'maxScriptBytes' => app(EditorLimits::class)->maxScriptBytes,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }
}
