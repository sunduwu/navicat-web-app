<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Writes authentication events to the dedicated "audit" log channel and stamps
 * last_login_at. Credentials are never logged (CLAUDE.md §13.12).
 *
 * The persistent, queryable audit log (database-backed) arrives in Phase 9; it will
 * subscribe to the same events.
 */
class RecordAuthenticationActivity
{
    public function __construct(private readonly Request $request) {}

    public function handleLogin(Login $event): void
    {
        if ($event->user instanceof User) {
            $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
        }

        $this->write('auth.login', ['user_id' => $event->user->getAuthIdentifier()]);
    }

    public function handleLogout(Logout $event): void
    {
        $this->write('auth.logout', ['user_id' => $event->user->getAuthIdentifier()]);
    }

    public function handleFailed(Failed $event): void
    {
        $this->write('auth.failed', [
            'email' => is_string($event->credentials['email'] ?? null) ? $event->credentials['email'] : null,
        ]);
    }

    public function handleLockout(Lockout $event): void
    {
        $this->write('auth.lockout', ['email' => $event->request->input('email')]);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function write(string $action, array $context): void
    {
        Log::channel('audit')->info($action, $context + [
            'ip' => $this->request->ip(),
            'user_agent' => substr((string) $this->request->userAgent(), 0, 255),
        ]);
    }
}
