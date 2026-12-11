<?php

declare(strict_types=1);

namespace App\Http\Requests\Schema;

use App\Enums\TableAction;
use App\Http\Requests\Data\TableLocation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/connections/{connection}/schema/table/action
 *
 * { database, schema, table, action: rename|truncate|drop, newName, cascade, confirmName, dryRun }
 */
class TableActionRequest extends FormRequest
{
    use TableLocation;

    private const NAME = ['string', 'max:128', 'regex:/^[^\x00-\x1F\x7F]+$/u'];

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
            'action' => ['required', Rule::in(array_map(static fn (TableAction $action): string => $action->value, TableAction::cases()))],
            'newName' => ['required_if:action,rename', 'nullable', ...self::NAME],
            'cascade' => ['sometimes', 'boolean'],
            // A dry run (the dialog's SQL preview) comes before the name is typed.
            'confirmName' => [Rule::requiredIf(fn (): bool => $this->input('action') === TableAction::Drop->value && ! $this->boolean('dryRun')), 'nullable', 'string', 'max:128'],
            'dryRun' => ['sometimes', 'boolean'],
        ];
    }

    public function action(): TableAction
    {
        return TableAction::from((string) $this->validated('action'));
    }

    public function newName(): ?string
    {
        $name = $this->validated('newName');

        return is_string($name) && $name !== '' ? $name : null;
    }

    public function confirmName(): ?string
    {
        $name = $this->validated('confirmName');

        return is_string($name) ? $name : null;
    }

    public function cascade(): bool
    {
        return $this->boolean('cascade');
    }

    public function dryRun(): bool
    {
        return $this->boolean('dryRun');
    }
}
