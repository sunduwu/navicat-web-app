<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdatePasswordRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class PasswordController extends Controller
{
    public function update(UpdatePasswordRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $user->forceFill(['password' => $request->string('password')->toString()])->save();

        // Invalidate the user's sessions on other devices after a password change.
        Auth::logoutOtherDevices($request->string('password')->toString());
        $request->session()->regenerate();

        Log::channel('audit')->info('auth.password_changed', ['user_id' => $user->id, 'ip' => $request->ip()]);

        return back()->with('success', 'Password updated.');
    }
}
