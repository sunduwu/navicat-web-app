<?php

declare(strict_types=1);

namespace App\Http\Requests\Connections;

use App\Models\ConnectionProfile;

/**
 * "Test connection" for settings typed in the dialog, before or without saving.
 * connection_id (optional) names the profile being edited, so a blank password field
 * tests with the saved password; its ownership is checked by the controller.
 */
class TestConnectionSettingsRequest extends ConnectionSettingsRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'connection_id' => ['nullable', 'integer'],
            ...$this->settingsRules(),
        ];
    }

    protected function existingProfile(): ?ConnectionProfile
    {
        $id = $this->input('connection_id');
        $user = $this->user();

        if (! is_numeric($id) || $user === null) {
            return null;
        }

        return ConnectionProfile::query()->whereKey((int) $id)->where('user_id', $user->id)->first();
    }
}
