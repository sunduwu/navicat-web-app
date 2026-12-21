<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdatePasswordRequest;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

class PasswordController extends Controller
{
    public function update(UpdatePasswordRequest $request, AuditLogger $audit): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $user->forceFill([
            'password' => $request->string('password')->toString(),
            'must_change_password' => false,
            'password_reset_at' => null,
        ])->save();

        // Invalidate the user's sessions on other devices after a password change.
        Auth::logoutOtherDevices($request->string('password')->toString());
        $request->session()->regenerate();

        $audit->record('auth.password_changed', $user);

        return back()->with('success', 'Password updated.');
    }
}
