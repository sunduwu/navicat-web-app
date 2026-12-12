<?php

declare(strict_types=1);

namespace App\Http\Requests\Objects;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/connections/{connection}/schema/object/preview and …/apply
 *
 * { database, schema, kind, name?, table?, lookupName?, statement, baseVersion?, planHash (apply) }
 *
 * The statement's size limit (bytes) and shape are checked by ObjectManagementService.
 */
class ObjectSaveRequest extends FormRequest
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
            ...$this->locationRules(),
            'statement' => ['required', 'string', 'max:4194304'],
            'baseVersion' => ['nullable', 'string', 'size:64'],
            'planHash' => [$this->routeIs('*.object.apply') ? 'required' : 'nullable', 'string', 'size:64'],
        ];
    }

    public function statement(): string
    {
        return (string) $this->validated('statement');
    }

    public function baseVersion(): ?string
    {
        $version = $this->validated('baseVersion');

        return is_string($version) ? $version : null;
    }

    public function planHash(): string
    {
        return (string) $this->validated('planHash');
    }
}
