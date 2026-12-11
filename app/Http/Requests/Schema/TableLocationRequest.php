<?php

declare(strict_types=1);

namespace App\Http\Requests\Schema;

use App\Http\Requests\Data\TableLocation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /api/connections/{connection}/schema/table?database=&schema=&table=
 *
 * Without a table, only the engine's designer info is returned (for a new table).
 */
class TableLocationRequest extends FormRequest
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
        return ['table' => ['nullable', 'string', 'max:128', 'regex:/^[^\x00-\x1F\x7F]+$/u']] + $this->tableRules();
    }

    public function database(): string
    {
        return (string) $this->validated('database');
    }

    public function hasTable(): bool
    {
        return is_string($this->validated('table')) && $this->validated('table') !== '';
    }
}
