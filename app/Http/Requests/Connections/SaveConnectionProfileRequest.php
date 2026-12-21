<?php

declare(strict_types=1);

namespace App\Http\Requests\Connections;

use App\Models\ConnectionProfile;
use Illuminate\Validation\Rule;

/**
 * Create (POST) or replace (PUT) a saved connection profile. The controller authorizes
 * through ConnectionProfilePolicy; an edit is also refused here, before validation, so a
 * shared user learns nothing from validation messages (Phase 9A).
 */
class SaveConnectionProfileRequest extends ConnectionSettingsRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $profile = $this->route('connection');

        return $user !== null && (! $profile instanceof ConnectionProfile || $user->can('update', $profile));
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $profile = $this->route('connection');

        return [
            'name' => [
                'required', 'string', 'max:100', 'regex:/^[^\x00-\x1F\x7F]+$/u',
                Rule::unique('connection_profiles', 'name')
                    ->where('user_id', $this->user()?->id)
                    ->ignore($profile instanceof ConnectionProfile ? $profile->id : null),
            ],
            'color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'folder' => ['nullable', 'string', 'max:100', 'regex:/^[^\x00-\x1F\x7F\/\\\\]+$/u'],
            // Update only: true removes the saved password; a blank password keeps it.
            'clear_password' => ['sometimes', 'boolean'],
            ...$this->settingsRules(),
        ];
    }

    /**
     * Model attributes (without the password).
     *
     * @return array<string, mixed>
     */
    public function profileAttributes(): array
    {
        $settings = $this->settings();

        return [
            'name' => trim((string) $this->validated('name')),
            'color' => $this->validated('color') !== null ? strtolower((string) $this->validated('color')) : null,
            'folder' => is_string($this->validated('folder')) && trim((string) $this->validated('folder')) !== '' ? trim((string) $this->validated('folder')) : null,
            'type' => $settings['type'],
            'host' => $settings['host'] ?? null,
            'port' => $settings['port'] ?? null,
            'username' => $settings['username'] ?? null,
            'database' => $settings['database'] ?? null,
            'file_path' => $settings['file_path'] ?? null,
            'ssl_mode' => $settings['ssl_mode'] ?? null,
            'connect_timeout' => $settings['connect_timeout'] ?? null,
            'query_timeout' => $settings['query_timeout'] ?? null,
            'options' => $settings['options'] ?? null,
        ];
    }

    public function clearsPassword(): bool
    {
        return $this->boolean('clear_password');
    }
}
