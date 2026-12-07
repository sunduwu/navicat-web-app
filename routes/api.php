<?php

declare(strict_types=1);

use App\Http\Controllers\Api\ConnectionProfileController;
use App\Http\Controllers\Api\ConnectionSessionController;
use App\Models\ConnectionProfile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| JSON API used by the workspace SPA
|--------------------------------------------------------------------------
|
| Loaded with the "web" middleware group under the /api prefix (bootstrap/app.php):
| the SPA authenticates with its session cookie and every state-changing request is
| CSRF-protected. There is no token authentication.
|
*/

// {connection} only resolves profiles owned by the current user; anything else is 404,
// so the API does not reveal whether another user's connection id exists.
Route::bind('connection', static fn (string $value): ConnectionProfile => ConnectionProfile::query()
    ->whereKey(ctype_digit($value) ? (int) $value : 0)
    ->where('user_id', Auth::id())
    ->firstOrFail());

Route::middleware(['auth', 'auth.session', 'active'])->name('api.')->group(function (): void {
    Route::get('connections', [ConnectionProfileController::class, 'index'])->name('connections.index');
    Route::post('connections', [ConnectionProfileController::class, 'store'])->middleware('throttle:30,1')->name('connections.store');

    // Opens a network connection: rate-limited per user.
    Route::post('connections/test', [ConnectionSessionController::class, 'testSettings'])
        ->middleware('throttle:database-connect')
        ->name('connections.test-settings');

    Route::prefix('connections/{connection}')->whereNumber('connection')->group(function (): void {
        Route::get('/', [ConnectionProfileController::class, 'show'])->name('connections.show');
        Route::put('/', [ConnectionProfileController::class, 'update'])->middleware('throttle:30,1')->name('connections.update');
        Route::delete('/', [ConnectionProfileController::class, 'destroy'])->name('connections.destroy');
        Route::post('duplicate', [ConnectionProfileController::class, 'duplicate'])->middleware('throttle:30,1')->name('connections.duplicate');

        Route::middleware('throttle:database-connect')->group(function (): void {
            Route::post('test', [ConnectionSessionController::class, 'test'])->name('connections.test');
            Route::post('connect', [ConnectionSessionController::class, 'connect'])->name('connections.connect');
            Route::post('reconnect', [ConnectionSessionController::class, 'reconnect'])->name('connections.reconnect');
        });

        Route::post('disconnect', [ConnectionSessionController::class, 'disconnect'])->name('connections.disconnect');
    });
});
