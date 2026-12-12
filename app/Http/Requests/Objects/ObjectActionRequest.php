<?php

declare(strict_types=1);

namespace App\Http\Requests\Objects;

use App\Enums\ObjectAction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/connections/{connection}/schema/object/action
 *
 * { database, schema, kind, name, table?, lookupName?, action: rename|drop|enable|disable|refresh, newName, confirmName, dryRun }
 */
class ObjectActionRequest extends FormRequest
{
    use ObjectLocation;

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
            ...$this->locationRules(true),
            'action' => ['required', Rule::in(array_map(static fn (ObjectAction $action): string => $action->value, ObjectAction::cases()))],
            'newName' => ['required_if:action,rename', 'nullable', ...self::$objectName],
            // A dry run (the dialog's SQL preview) comes before the name is typed.
            'confirmName' => [Rule::requiredIf(fn (): bool => $this->input('action') === ObjectAction::Drop->value && ! $this->boolean('dryRun')), 'nullable', 'string', 'max:128'],
            'dryRun' => ['sometimes', 'boolean'],
        ];
    }

    public function action(): ObjectAction
    {
        return ObjectAction::from((string) $this->validated('action'));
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

    public function dryRun(): bool
    {
        return $this->boolean('dryRun');
    }
}
