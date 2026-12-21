<?php

declare(strict_types=1);

namespace App\Http\Requests\Connections;

use App\Enums\ConnectionAccessLevel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Grant or change a share: read or write (Phase 9A). Authorized by the controller.
 */
class ShareConnectionRequest extends FormRequest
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
            'access' => ['required', Rule::in([ConnectionAccessLevel::Read->value, ConnectionAccessLevel::Write->value])],
        ];
    }

    public function level(): ConnectionAccessLevel
    {
        return ConnectionAccessLevel::from($this->string('access')->toString());
    }
}
