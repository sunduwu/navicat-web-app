<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Http\Request;

/**
 * Records authentication events in the audit log (database and "audit" channel) and
 * stamps last_login_at. Credentials are never logged (CLAUDE.md §13.12).
 */
class RecordAuthenticationActivity
{
    public function __construct(
        private readonly Request $request,
        private readonly AuditLogger $audit,
    ) {}

    public function handleLogin(Login $event): void
    {
        if ($event->user instanceof User) {
            $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
        }

        $this->write('auth.login', $event->user instanceof User ? $event->user : null);
    }

    public function handleLogout(Logout $event): void
    {
        $this->write('auth.logout', $event->user instanceof User ? $event->user : null);
    }

    public function handleFailed(Failed $event): void
    {
        $this->write('auth.failed', null, [
            'email' => is_string($event->credentials['email'] ?? null) ? $event->credentials['email'] : null,
        ]);
    }

    public function handleLockout(Lockout $event): void
    {
        $email = $event->request->input('email');
        $this->write('auth.lockout', null, ['email' => is_string($email) ? substr($email, 0, 255) : null]);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function write(string $action, ?User $user, array $context = []): void
    {
        $this->audit->record($action, $user, $context + [
            'user_agent' => substr((string) $this->request->userAgent(), 0, 255),
        ]);
    }
}
