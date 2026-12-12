<?php

declare(strict_types=1);

namespace App\Http\Requests\Objects;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/connections/{connection}/schema/object/run
 *
 * { database, schema, kind: procedure|function, name, lookupName?, arguments: list<string|null> }
 *
 * Arguments are bound by the driver, never written into SQL.
 */
class RunRoutineRequest extends FormRequest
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
            'kind' => ['required', Rule::in(['procedure', 'function'])],
            'arguments' => ['present', 'array', 'list', 'max:100'],
            'arguments.*' => ['nullable', 'string', 'max:65535'],
        ];
    }

    /**
     * @return list<?string>
     */
    public function arguments(): array
    {
        $arguments = $this->validated('arguments');

        return array_values(array_map(static fn (mixed $value): ?string => is_string($value) ? $value : null, is_array($arguments) ? $arguments : []));
    }
}
