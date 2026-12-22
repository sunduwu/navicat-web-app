<?php

declare(strict_types=1);

use App\Exceptions\Backup\BackupRejectedException;
use App\Exceptions\Database\DatabaseDriverException;
use App\Exceptions\Export\ExportRejectedException;
use App\Exceptions\Import\ImportRejectedException;
use App\Http\Middleware\EnsurePasswordIsCurrent;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

$isApi = static fn (Request $request): bool => $request->is('api/*');

$apiError = static fn (string $code, string $message, int $status, array $headers = []): JsonResponse => response()->json(
    ['error' => ['code' => $code, 'message' => $message]],
    $status,
    $headers,
);

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // The SPA's JSON API uses the session (web group: cookies + CSRF), never tokens.
            Route::middleware('web')->prefix('api')->group(base_path('routes/api.php'));

            // Coarse per-IP limit on the login endpoint, in addition to the per-account
            // limiter inside LoginRequest.
            RateLimiter::for('login', fn (Request $request): Limit => Limit::perMinute(20)->by((string) $request->ip()));

            // Every test/connect opens an outbound network connection: limit per user so
            // the server cannot be used to scan hosts or brute-force database passwords.
            RateLimiter::for('database-connect', fn (Request $request): Limit => Limit::perMinute(
                max(1, (int) config('database-connections.connect_attempts_per_minute', 20)),
            )->by('db-connect:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

            // Explorer metadata reads (each may open a connection when not cached).
            RateLimiter::for('database-metadata', fn (Request $request): Limit => Limit::perMinute(
                max(1, (int) config('database-connections.metadata_requests_per_minute', 240)),
            )->by('db-metadata:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

            // SQL editor runs: each one opens a connection and may run many statements.
            RateLimiter::for('database-query', fn (Request $request): Limit => Limit::perMinute(
                max(1, (int) config('database-connections.editor.runs_per_minute', 60)),
            )->by('db-query:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

            // Table data viewer: pages, counts and applied edits (each opens a connection).
            RateLimiter::for('database-data', fn (Request $request): Limit => Limit::perMinute(
                max(1, (int) config('database-connections.data.requests_per_minute', 120)),
            )->by('db-data:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

            // Table designer: previews and changes read the live table (and may run DDL).
            RateLimiter::for('database-schema', fn (Request $request): Limit => Limit::perMinute(
                max(1, (int) config('database-connections.schema.requests_per_minute', 60)),
            )->by('db-schema:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

            // Background exports: each one may read whole tables.
            RateLimiter::for('exports', fn (Request $request): Limit => Limit::perMinute(
                max(1, (int) config('database-connections.exports.requests_per_minute', 20)),
            )->by('exports:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

            // Phase 9B: starting backups and restores, and saving schedules.
            RateLimiter::for('backups', fn (Request $request): Limit => Limit::perMinute(10)
                ->by('backups:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

            // Phase 9C: the server monitor reads one section every five seconds.
            RateLimiter::for('server-monitor', fn (Request $request): Limit => Limit::perMinute(120)
                ->by('server-monitor:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

            // Imports: beginning one and reading its file; the file's pieces on their own.
            RateLimiter::for('imports', fn (Request $request): Limit => Limit::perMinute(
                max(1, (int) config('database-connections.imports.requests_per_minute', 20)),
            )->by('imports:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
            RateLimiter::for('import-pieces', fn (Request $request): Limit => Limit::perMinute(
                max(1, (int) config('database-connections.imports.pieces_per_minute', 600)),
            )->by('import-pieces:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

            // Database-wide object searches: one request may read every schema's
            // catalogue (once per cache lifetime), so they get a tighter budget.
            RateLimiter::for('database-search', fn (Request $request): Limit => Limit::perMinute(
                max(1, (int) config('database-connections.metadata_searches_per_minute', 30)),
            )->by('db-search:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            SecurityHeaders::class,
            HandleInertiaRequests::class,
        ]);

        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'password.current' => EnsurePasswordIsCurrent::class,
        ]);

        // SQL is kept byte for byte: editor positions (statement ranges, the cursor) are
        // line/column offsets into it, and saved scripts must not change.
        // Table data (filters, search, edited cells) is kept as typed too: a cell set to
        // "" or " x" must not be stored as NULL or "x".
        // The same goes for an export's filter, row keys and options (a tab as delimiter),
        // and for an import's options and mappings (a field named " id").
        $isTableData = static fn (Request $request): bool => $request->is('api/connections/*/data/*', 'api/connections/*/exports', 'api/connections/*/imports', 'api/imports/*');
        // SSH secrets are used exactly as typed (the database password is a default exception).
        $middleware->trimStrings(except: ['sql', 'ssh.password', 'ssh.passphrase', $isTableData]);
        $middleware->convertEmptyStringsToNull(except: [$isTableData]);

        $middleware->redirectGuestsTo(fn (): string => route('login'));
        $middleware->redirectUsersTo(fn (): string => route('workspace'));
    })
    ->withExceptions(function (Exceptions $exceptions) use ($isApi, $apiError): void {
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation']);

        // Database errors are outcomes of user actions (wrong password, unreachable host,
        // SQL error), already sanitized and written to the audit log. Reporting them would
        // flood laravel.log with stack traces. Unexpected failures are still logged by
        // DatabaseConnectionManager (sanitized) and every other exception is reported.
        $exceptions->dontReport([DatabaseDriverException::class, ExportRejectedException::class, ImportRejectedException::class, BackupRejectedException::class]);

        // Every API error has the shape {"error": {"code", "message"}} (validation
        // errors keep Laravel's {"message", "errors"} shape for field messages).
        $exceptions->shouldRenderJsonWhen(fn (Request $request): bool => $isApi($request) || $request->expectsJson());

        // Database errors carry messages already sanitized by DatabaseConnectionManager.
        $exceptions->render(function (DatabaseDriverException $exception, Request $request) use ($isApi, $apiError): ?JsonResponse {
            if (! $isApi($request)) {
                return null;
            }

            $status = match ($exception->errorCode()) {
                'not_connected' => 409,
                'connection_failed' => 502,
                'connection_timeout' => 504,
                'driver_unavailable' => 503,
                'run_not_found' => 404,
                'run_in_progress' => 409,
                'object_not_found' => 404,
                'schema_stale', 'preview_mismatch' => 409,
                'session_gone', 'query_changed', 'nothing_running', 'session_protected' => 409,
                default => 422,
            };

            return $apiError($exception->errorCode(), $exception->getMessage(), $status);
        });

        $exceptions->render(fn (ExportRejectedException $e, Request $request): ?JsonResponse => $isApi($request)
            ? $apiError($e->errorCode, $e->getMessage(), $e->status)
            : null);

        $exceptions->render(fn (ImportRejectedException $e, Request $request): ?JsonResponse => $isApi($request)
            ? $apiError($e->errorCode, $e->getMessage(), $e->status)
            : null);

        $exceptions->render(fn (BackupRejectedException $e, Request $request): ?JsonResponse => $isApi($request)
            ? $apiError($e->errorCode, $e->getMessage(), $e->status)
            : null);

        $exceptions->render(fn (AuthenticationException $e, Request $request): ?JsonResponse => $isApi($request)
            ? $apiError('unauthenticated', 'Your session has expired. Sign in again.', 401)
            : null);

        $exceptions->render(fn (AuthorizationException|AccessDeniedHttpException $e, Request $request): ?JsonResponse => $isApi($request)
            ? $apiError('forbidden', 'You are not allowed to perform this action.', 403)
            : null);

        $exceptions->render(fn (NotFoundHttpException $e, Request $request): ?JsonResponse => $isApi($request)
            ? $apiError('not_found', 'The requested resource was not found.', 404)
            : null);

        $exceptions->render(fn (TooManyRequestsHttpException $e, Request $request): ?JsonResponse => $isApi($request)
            ? $apiError('too_many_requests', 'Too many attempts. Try again in a minute.', 429, $e->getHeaders())
            : null);

        $exceptions->render(function (HttpException $e, Request $request) use ($isApi, $apiError): ?JsonResponse {
            if (! $isApi($request) || $e->getStatusCode() === 422) {
                return null;
            }

            // CSRF mismatch (419) and other HTTP errors; never internal details.
            return $apiError($e->getStatusCode() === 419 ? 'csrf_mismatch' : 'http_error', $e->getStatusCode() === 419 ? 'Your session expired. Reload the page.' : 'The request could not be completed.', $e->getStatusCode());
        });
    })->create();
