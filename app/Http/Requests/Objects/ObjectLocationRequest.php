<?php

declare(strict_types=1);

namespace App\Http\Requests\Objects;

use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /api/connections/{connection}/schema/object?database=&schema=&kind=&name=&table=&lookupName=
 *
 * Without a name, only the engine's object editor info is returned (for a new object).
 */
class ObjectLocationRequest extends FormRequest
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
        return $this->locationRules();
    }
}
