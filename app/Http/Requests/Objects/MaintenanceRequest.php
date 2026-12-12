<?php

declare(strict_types=1);

namespace App\Http\Requests\Objects;

use App\Enums\MaintenanceAction;
use App\Http\Requests\Data\TableLocation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/connections/{connection}/schema/object/maintenance
 *
 * { database, schema, table, action: analyze|optimize|vacuum, dryRun }
 */
class MaintenanceRequest extends FormRequest
{
    use TableLocation;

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
            ...$this->tableRules(),
            'action' => ['required', Rule::in(array_map(static fn (MaintenanceAction $action): string => $action->value, MaintenanceAction::cases()))],
            'dryRun' => ['sometimes', 'boolean'],
        ];
    }

    public function action(): MaintenanceAction
    {
        return MaintenanceAction::from((string) $this->validated('action'));
    }

    public function dryRun(): bool
    {
        return $this->boolean('dryRun');
    }
}
