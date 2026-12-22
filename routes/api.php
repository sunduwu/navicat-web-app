<?php

declare(strict_types=1);

use App\Enums\Permission;
use App\Http\Controllers\Api\Admin\AuditLogController;
use App\Http\Controllers\Api\Admin\RolePermissionController;
use App\Http\Controllers\Api\Admin\UserConnectionController;
use App\Http\Controllers\Api\Admin\UserController;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\BackupScheduleController;
use App\Http\Controllers\Api\ConnectionProfileController;
use App\Http\Controllers\Api\ConnectionSessionController;
use App\Http\Controllers\Api\ConnectionShareController;
use App\Http\Controllers\Api\ExplorerController;
use App\Http\Controllers\Api\ExportController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\ObjectController;
use App\Http\Controllers\Api\QueryController;
use App\Http\Controllers\Api\QueryHistoryController;
use App\Http\Controllers\Api\RestoreController;
use App\Http\Controllers\Api\SavedQueryController;
use App\Http\Controllers\Api\SchemaController;
use App\Http\Controllers\Api\ServerMonitorController;
use App\Http\Controllers\Api\TableDataController;
use App\Models\BackupSchedule;
use App\Models\ConnectionProfile;
use App\Models\DatabaseBackup;
use App\Models\DatabaseRestore;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\QueryHistoryEntry;
use App\Models\SavedQuery;
use App\Models\User;
use App\Services\Access\ConnectionAccess;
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

// {connection} only resolves profiles the current user owns or that are shared with them;
// anything else is 404, so the API does not reveal whether another user's connection id exists.
Route::bind('connection', static function (string $value): ConnectionProfile {
    $user = Auth::user();
    abort_unless($user instanceof User, 404);

    return app(ConnectionAccess::class)->accessible($user)
        ->whereKey(ctype_digit($value) ? (int) $value : 0)
        ->firstOrFail();
});

Route::bind('historyEntry', static fn (string $value): QueryHistoryEntry => QueryHistoryEntry::query()
    ->whereKey(ctype_digit($value) ? (int) $value : 0)
    ->where('user_id', Auth::id())
    ->firstOrFail());

Route::bind('savedQuery', static fn (string $value): SavedQuery => SavedQuery::query()
    ->whereKey(ctype_digit($value) ? (int) $value : 0)
    ->where('user_id', Auth::id())
    ->firstOrFail());

Route::bind('export', static fn (string $value): DataExport => DataExport::query()
    ->whereKey($value)
    ->where('user_id', Auth::id())
    ->firstOrFail());

Route::bind('import', static fn (string $value): DataImport => DataImport::query()
    ->whereKey($value)
    ->where('user_id', Auth::id())
    ->firstOrFail());

// Phase 9B: a backup the user may see (BackupAccess), their own restores, and schedules
// of connections they may back up. Anything else is 404.
Route::bind('backup', static fn (string $value): DatabaseBackup => BackupController::visible($value));

Route::bind('restore', static fn (string $value): DatabaseRestore => DatabaseRestore::query()
    ->whereKey($value)
    ->where('created_by', Auth::id())
    ->firstOrFail());

Route::bind('backupSchedule', static function (string $value): BackupSchedule {
    $schedule = BackupSchedule::query()->whereKey(ctype_digit($value) ? (int) $value : 0)->firstOrFail();
    abort_unless(Auth::user()?->can(Permission::BackupDatabases->value, $schedule->connectionProfile) === true, 404);

    return $schedule;
});

Route::middleware(['auth', 'auth.session', 'active', 'password.current'])->name('api.')->group(function (): void {
    // Phase 9A: administration. Escalation rules are enforced by App\Services\Access\UserAdministration.
    Route::prefix('admin')->name('admin.')->middleware('throttle:60,1')->group(function (): void {
        Route::get('audit', [AuditLogController::class, 'index'])->middleware('can:audit.view')->name('audit.index');
        // Readable by users.manage holders; the request lets only the Super Administrator save.
        Route::get('roles', [RolePermissionController::class, 'index'])->middleware('can:users.manage')->name('roles.index');
        Route::put('roles/{role}', [RolePermissionController::class, 'update'])->middleware('can:users.manage')->name('roles.update');
    });

    Route::prefix('admin')->name('admin.')->middleware(['can:users.manage', 'throttle:60,1'])->group(function (): void {
        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::put('users/{user}', [UserController::class, 'update'])->whereNumber('user')->name('users.update');
        Route::post('users/{user}/deactivate', [UserController::class, 'deactivate'])->whereNumber('user')->name('users.deactivate');
        Route::post('users/{user}/reactivate', [UserController::class, 'reactivate'])->whereNumber('user')->name('users.reactivate');
        Route::post('users/{user}/password', [UserController::class, 'resetPassword'])->whereNumber('user')->name('users.password');
        Route::get('roles/assignable', [UserController::class, 'assignableRoles'])->name('roles.assignable');

        Route::prefix('users/{user}/connections')->whereNumber('user')->name('users.connections.')->group(function (): void {
            Route::get('/', [UserConnectionController::class, 'index'])->name('index');
            Route::put('{profile}/shares/{member}', [UserConnectionController::class, 'updateShare'])->whereNumber(['profile', 'member'])->name('shares.update');
            Route::delete('{profile}/shares/{member}', [UserConnectionController::class, 'destroyShare'])->whereNumber(['profile', 'member'])->name('shares.destroy');
            Route::post('{profile}/transfer', [UserConnectionController::class, 'transfer'])->whereNumber('profile')->name('transfer');
        });
    });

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
        Route::delete('ssh-host-key', [ConnectionProfileController::class, 'forgetHostKey'])->middleware('throttle:30,1')->name('connections.forget-ssh-host-key');

        // Phase 9A: the owner shares the connection with chosen users.
        Route::middleware('throttle:30,1')->name('connections.shares.')->group(function (): void {
            Route::get('shares', [ConnectionShareController::class, 'index'])->name('index');
            Route::get('share-candidates', [ConnectionShareController::class, 'candidates'])->name('candidates');
            Route::put('shares/{user}', [ConnectionShareController::class, 'update'])->whereNumber('user')->name('update');
            Route::delete('shares/{user}', [ConnectionShareController::class, 'destroy'])->whereNumber('user')->name('destroy');
        });

        Route::middleware('throttle:database-connect')->group(function (): void {
            Route::post('test', [ConnectionSessionController::class, 'test'])->name('connections.test');
            Route::post('connect', [ConnectionSessionController::class, 'connect'])->name('connections.connect');
            Route::post('reconnect', [ConnectionSessionController::class, 'reconnect'])->name('connections.reconnect');
        });

        Route::post('disconnect', [ConnectionSessionController::class, 'disconnect'])->name('connections.disconnect');

        // SQL editor. A run executes a whole script; cancel interrupts it from a second request.
        Route::post('query', [QueryController::class, 'run'])->middleware('throttle:database-query')->name('query.run');
        Route::post('query/{run}/cancel', [QueryController::class, 'cancel'])
            ->whereUuid('run')
            ->middleware('throttle:30,1')
            ->name('query.cancel');

        // Table data viewer: rows, exact count, and edits applied in one transaction.
        Route::prefix('data')->middleware('throttle:database-data')->name('data.')->group(function (): void {
            Route::post('rows', [TableDataController::class, 'rows'])->name('rows');
            Route::post('count', [TableDataController::class, 'count'])->name('count');
            Route::post('changes', [TableDataController::class, 'changes'])->name('changes');
        });

        // Table designer: the editable definition, DDL previews, applied changes and
        // table actions (rename, truncate, drop). Changes need schema.modify.
        Route::prefix('schema/table')->middleware('throttle:database-schema')->name('schema.')->group(function (): void {
            Route::get('/', [SchemaController::class, 'table'])->name('table');
            Route::post('preview', [SchemaController::class, 'preview'])->name('preview');
            Route::post('apply', [SchemaController::class, 'apply'])->name('apply');
            Route::post('action', [SchemaController::class, 'action'])->name('action');
        });

        // Object editor: views, materialized views, procedures, functions and triggers as
        // their CREATE statement; object actions; table maintenance. Changes need
        // schema.modify; running a routine needs sql.execute.
        Route::prefix('schema/object')->middleware('throttle:database-schema')->name('object.')->group(function (): void {
            Route::get('/', [ObjectController::class, 'show'])->name('show');
            Route::post('preview', [ObjectController::class, 'preview'])->name('preview');
            Route::post('apply', [ObjectController::class, 'apply'])->name('apply');
            Route::post('action', [ObjectController::class, 'action'])->name('action');
            Route::post('maintenance', [ObjectController::class, 'maintenance'])->name('maintenance');
        });
        Route::post('schema/object/run', [ObjectController::class, 'run'])->middleware('throttle:database-query')->name('object.run');

        // Background export of a table, chosen rows, several tables or a query result.
        Route::post('exports', [ExportController::class, 'store'])->middleware('throttle:exports')->name('exports.store');

        // Phase 9B: a backup of one database, and the connection's backup schedules.
        Route::post('backups', [BackupController::class, 'store'])->middleware('throttle:backups')->name('backups.store');
        Route::post('backup-schedules', [BackupScheduleController::class, 'store'])->middleware('throttle:backups')->name('backup-schedules.store');

        // Phase 9C: what runs on the server. The tab reads one section every few seconds.
        Route::prefix('monitor')->middleware('throttle:server-monitor')->name('monitor.')->group(function (): void {
            Route::get('processes', [ServerMonitorController::class, 'processes'])->name('processes');
            Route::get('status', [ServerMonitorController::class, 'status'])->name('status');
            Route::get('variables', [ServerMonitorController::class, 'variables'])->name('variables');
            Route::get('jobs', [ServerMonitorController::class, 'jobs'])->name('jobs');
            Route::post('processes/stop', [ServerMonitorController::class, 'stop'])->name('stop');
            Route::post('processes/kill', [ServerMonitorController::class, 'kill'])->name('kill');
        });

        // Import of a file: begun here, uploaded and run through /imports/{import}.
        Route::post('imports', [ImportController::class, 'store'])->middleware('throttle:imports')->name('imports.store');

        // Database explorer (read-only metadata). Object names are query parameters.
        Route::prefix('explorer')->middleware('throttle:database-metadata')->name('explorer.')->group(function (): void {
            Route::get('databases', [ExplorerController::class, 'databases'])->name('databases');
            Route::get('schemas', [ExplorerController::class, 'schemas'])->name('schemas');
            Route::get('objects', [ExplorerController::class, 'objects'])->name('objects');
            Route::get('routines', [ExplorerController::class, 'routines'])->name('routines');
            Route::get('triggers', [ExplorerController::class, 'triggers'])->name('triggers');
            Route::get('structure', [ExplorerController::class, 'structure'])->name('structure');
            Route::get('definition', [ExplorerController::class, 'definition'])->name('definition');
            Route::get('search', [ExplorerController::class, 'search'])->middleware('throttle:database-search')->name('search');
            Route::post('refresh', [ExplorerController::class, 'refresh'])->name('refresh');
        });
    });

    // Phase 9B: backups kept on the server; files only leave through "download".
    Route::get('backups', [BackupController::class, 'index'])->name('backups.index');
    Route::prefix('backups/{backup}')->whereUuid('backup')->group(function (): void {
        Route::post('cancel', [BackupController::class, 'cancel'])->middleware('throttle:60,1')->name('backups.cancel');
        Route::get('download', [BackupController::class, 'download'])->middleware('throttle:60,1')->name('backups.download');
        Route::delete('/', [BackupController::class, 'destroy'])->middleware('throttle:60,1')->name('backups.destroy');
        Route::post('restore', [RestoreController::class, 'store'])->middleware('throttle:backups')->name('backups.restore');
    });
    Route::get('restores', [RestoreController::class, 'index'])->name('restores.index');
    Route::post('restores/{restore}/cancel', [RestoreController::class, 'cancel'])->whereUuid('restore')->middleware('throttle:60,1')->name('restores.cancel');
    Route::get('backup-schedules', [BackupScheduleController::class, 'index'])->name('backup-schedules.index');
    Route::prefix('backup-schedules/{backupSchedule}')->whereNumber('backupSchedule')->middleware('throttle:backups')->group(function (): void {
        Route::put('/', [BackupScheduleController::class, 'update'])->name('backup-schedules.update');
        Route::delete('/', [BackupScheduleController::class, 'destroy'])->name('backup-schedules.destroy');
    });

    // The user's own exports; files are only ever sent through "download".
    Route::get('exports', [ExportController::class, 'index'])->name('exports.index');
    Route::prefix('exports/{export}')->whereUuid('export')->group(function (): void {
        Route::post('cancel', [ExportController::class, 'cancel'])->middleware('throttle:60,1')->name('exports.cancel');
        Route::get('download', [ExportController::class, 'download'])->middleware('throttle:60,1')->name('exports.download');
        Route::delete('/', [ExportController::class, 'destroy'])->middleware('throttle:60,1')->name('exports.destroy');
    });

    // The user's own imports. The file arrives in pieces; the worker reads and runs it.
    Route::get('imports', [ImportController::class, 'index'])->name('imports.index');
    Route::prefix('imports/{import}')->whereUuid('import')->group(function (): void {
        Route::get('/', [ImportController::class, 'show'])->middleware('throttle:120,1')->name('imports.show');
        Route::put('file', [ImportController::class, 'append'])->middleware('throttle:import-pieces')->name('imports.append');
        Route::post('inspect', [ImportController::class, 'inspect'])->middleware('throttle:imports')->name('imports.inspect');
        Route::post('start', [ImportController::class, 'start'])->middleware('throttle:60,1')->name('imports.start');
        Route::post('cancel', [ImportController::class, 'cancel'])->middleware('throttle:60,1')->name('imports.cancel');
        Route::get('rejected', [ImportController::class, 'rejected'])->middleware('throttle:60,1')->name('imports.rejected');
        Route::delete('/', [ImportController::class, 'destroy'])->middleware('throttle:60,1')->name('imports.destroy');
    });

    // The user's own SQL editor history and saved scripts.
    Route::get('query-history', [QueryHistoryController::class, 'index'])->name('query-history.index');
    Route::delete('query-history', [QueryHistoryController::class, 'clear'])->name('query-history.clear');
    Route::get('query-history/{historyEntry}', [QueryHistoryController::class, 'show'])->name('query-history.show');
    Route::delete('query-history/{historyEntry}', [QueryHistoryController::class, 'destroy'])->name('query-history.destroy');

    Route::get('saved-queries', [SavedQueryController::class, 'index'])->name('saved-queries.index');
    Route::post('saved-queries', [SavedQueryController::class, 'store'])->middleware('throttle:60,1')->name('saved-queries.store');
    Route::get('saved-queries/{savedQuery}', [SavedQueryController::class, 'show'])->name('saved-queries.show');
    Route::put('saved-queries/{savedQuery}', [SavedQueryController::class, 'update'])->middleware('throttle:60,1')->name('saved-queries.update');
    Route::delete('saved-queries/{savedQuery}', [SavedQueryController::class, 'destroy'])->name('saved-queries.destroy');
});
