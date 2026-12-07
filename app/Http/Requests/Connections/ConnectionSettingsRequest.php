<?php

declare(strict_types=1);

namespace App\Http\Requests\Connections;

use App\Enums\DatabaseType;
use App\Enums\SslMode;
use App\Services\Database\EngineCatalog;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validation shared by every request carrying connection settings.
 *
 * These checks are the first layer only: ConnectionPolicy re-validates host, port and
 * file path (DNS resolution, SSRF ranges, allowed directories) when a connection is
 * actually opened, and drivers reject DSN-breaking characters.
 */
abstract class ConnectionSettingsRequest extends FormRequest
{
    /** RFC 1123 host name, IPv4, or bracket-less IPv6. */
    private const HOST_PATTERN = '/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*\.?|[0-9A-Fa-f:.]+)$/';

    /** Relative path below the SQLite directory: name segments only, no "..". */
    private const FILE_PATTERN = '/^(?!.*(?:^|\/)\.\.?(?:\/|$))[A-Za-z0-9_\-. ]+(?:\/[A-Za-z0-9_\-. ]+)*$/';

    /** No control characters, ';' or quotes (DSN / conninfo separators). */
    private const SAFE_NAME_PATTERN = '/^[^\x00-\x1F\x7F;\'"\\\\]+$/u';

    /**
     * @return array<string, list<mixed>>
     */
    protected function settingsRules(): array
    {
        $type = DatabaseType::tryFrom((string) $this->input('type'));
        $fileBased = $type?->isFileBased() ?? false;
        $timeouts = (array) config('database-connections.timeouts', []);

        return [
            'type' => ['required', 'string', Rule::enum(DatabaseType::class), $this->engineAvailable()],
            'host' => $fileBased ? ['prohibited'] : ['required', 'string', 'max:253', 'regex:'.self::HOST_PATTERN],
            'port' => $fileBased ? ['prohibited'] : ['nullable', 'integer', 'between:1,65535'],
            'username' => $fileBased ? ['prohibited'] : ['required', 'string', 'max:128', 'regex:'.self::SAFE_NAME_PATTERN],
            'password' => $fileBased ? ['prohibited'] : ['nullable', 'string', 'max:1024'],
            'database' => $fileBased ? ['prohibited'] : ['nullable', 'string', 'max:128', 'regex:'.self::SAFE_NAME_PATTERN],
            'file_path' => $fileBased ? ['required', 'string', 'max:255', 'regex:'.self::FILE_PATTERN] : ['prohibited'],
            'ssl_mode' => ['nullable', 'string', Rule::in($this->sslModes($type))],
            'connect_timeout' => ['nullable', 'integer', 'between:1,'.(int) ($timeouts['connect_max'] ?? 60)],
            'query_timeout' => ['nullable', 'integer', 'between:1,'.(int) ($timeouts['query_max'] ?? 600)],
        ];
    }

    /**
     * Validated settings in the shape ConnectionConfigFactory::fromInput() expects.
     *
     * @return array{type: string, host?: string|null, port?: int|null, username?: string|null, database?: string|null, file_path?: string|null, ssl_mode?: string|null, connect_timeout?: int|null, query_timeout?: int|null}
     */
    public function settings(): array
    {
        $type = DatabaseType::from((string) $this->validated('type'));
        $timeouts = (array) config('database-connections.timeouts', []);

        return [
            'type' => $type->value,
            'host' => $this->stringOrNull('host'),
            'port' => $this->filled('port') ? (int) $this->validated('port') : null,
            'username' => $this->stringOrNull('username'),
            'database' => $this->stringOrNull('database'),
            'file_path' => $this->stringOrNull('file_path'),
            'ssl_mode' => $this->stringOrNull('ssl_mode') ?? ($type->isFileBased() ? SslMode::Disable->value : SslMode::Prefer->value),
            'connect_timeout' => $this->filled('connect_timeout') ? (int) $this->validated('connect_timeout') : (int) ($timeouts['connect_default'] ?? 10),
            'query_timeout' => $this->filled('query_timeout') ? (int) $this->validated('query_timeout') : (int) ($timeouts['query_default'] ?? 30),
        ];
    }

    /**
     * The password typed in the form, untrimmed; null when left blank.
     */
    public function password(): ?string
    {
        $password = $this->validated('password');

        return is_string($password) && $password !== '' ? $password : null;
    }

    /**
     * @return list<string>
     */
    private function sslModes(?DatabaseType $type): array
    {
        // Certificate-verifying modes and MySQL "require" need CA upload (Phase 8).
        return match ($type) {
            DatabaseType::SQLite => [SslMode::Disable->value],
            DatabaseType::PostgreSQL => [SslMode::Disable->value, SslMode::Prefer->value, SslMode::Require->value],
            default => [SslMode::Disable->value, SslMode::Prefer->value],
        };
    }

    private function engineAvailable(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $type = DatabaseType::tryFrom((string) $value);

            if ($type === null) {
                return;
            }

            $engine = app(EngineCatalog::class)->describe($type);

            if (! $engine['driverRegistered']) {
                $fail(sprintf('%s connections are planned for Phase %d and not available yet.', $engine['label'], $engine['plannedPhase']));
            } elseif (! $engine['extensionLoaded']) {
                $fail(sprintf('%s connections are unavailable: the PHP extension "%s" is not loaded on the server.', $engine['label'], $engine['requiredExtension']));
            }
        };
    }

    private function stringOrNull(string $key): ?string
    {
        $value = $this->validated($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
