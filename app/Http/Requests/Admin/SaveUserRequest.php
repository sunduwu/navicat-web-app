<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Create (POST, with an initial password) or edit (PUT) a user account (Phase 9A).
 * The users.manage permission is checked by the route; escalation rules by the service.
 */
class SaveUserRequest extends FormRequest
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
        $target = $this->route('user');
        $creating = ! $target instanceof User;

        return [
            'name' => ['required', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/u'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($creating ? null : $target->id)],
            'role' => [$creating ? 'nullable' : 'required', Rule::enum(Role::class)],
            ...($creating ? ['password' => ['required', 'string', 'max:1024', Password::defaults(), 'confirmed']] : []),
        ];
    }

    public function role(): Role
    {
        $role = $this->input('role');

        return is_string($role) && $role !== '' ? Role::from($role) : Role::default();
    }
}
