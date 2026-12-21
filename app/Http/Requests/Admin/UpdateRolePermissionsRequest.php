<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\Permission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The full permission list of one role (Phase 9A). Super Administrator only (route).
 */
class UpdateRolePermissionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSuperAdministrator() === true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'permissions' => ['present', 'array', 'max:'.count(Permission::cases())],
            'permissions.*' => ['string', 'distinct', Rule::enum(Permission::class)],
        ];
    }

    /**
     * @return list<Permission>
     */
    public function permissions(): array
    {
        /** @var list<string> $values */
        $values = $this->input('permissions', []);

        return array_map(static fn (string $value): Permission => Permission::from($value), $values);
    }
}
