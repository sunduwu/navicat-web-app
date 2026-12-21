<?php

declare(strict_types=1);

namespace App\Http\Requests\Backup;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The shape of a schedule; its rules (retention, weekday, names) are checked by
 * BackupScheduleService, which the console shares.
 */
class SaveBackupScheduleRequest extends FormRequest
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
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'database' => [$required, 'string', 'max:255'],
            'tables' => ['sometimes', 'nullable', 'array', 'max:500'],
            'tables.*' => ['array:schema,name'],
            'content' => [$required, 'string'],
            'frequency' => [$required, 'string'],
            'weekday' => ['sometimes', 'nullable', 'integer'],
            'time' => [$required, 'string'],
            'keep_last' => ['sometimes', 'nullable', 'integer'],
            'keep_days' => ['sometimes', 'nullable', 'integer'],
            'enabled' => ['sometimes', 'boolean'],
        ];
    }
}
