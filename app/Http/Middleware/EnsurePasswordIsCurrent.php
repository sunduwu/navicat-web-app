<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A password typed by an administrator (new account or reset) must be changed before
 * anything else (Phase 9A). The API refuses with 409; the workspace page renders only
 * the change-password screen (its props say so) and settings/password stays reachable.
 */
class EnsurePasswordIsCurrent
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->must_change_password) {
            return response()->json(['error' => [
                'code' => 'password_change_required',
                'message' => 'Change your password to continue.',
            ]], 409);
        }

        return $next($request);
    }
}
