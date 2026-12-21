<?php

declare(strict_types=1);

namespace App\Http\Requests\Backup;

use App\Enums\Backup\RestoreMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StartRestoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'connection' => ['required', 'integer'],
            'mode' => ['required', Rule::enum(RestoreMode::class)],
            'database' => ['required', 'string', 'max:255'],
            'confirmation' => ['nullable', 'string', 'max:255'],
            'keep_owners' => ['required', 'boolean'],
        ];
    }
}
