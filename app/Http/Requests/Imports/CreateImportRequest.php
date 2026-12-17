<?php

declare(strict_types=1);

namespace App\Http\Requests\Imports;

use App\Data\Import\ImportLimits;
use App\Enums\ImportFormat;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Begin an import: the file that will be uploaded and where it goes. A table of null
 * means a new table (rows) or none (an SQL file).
 */
class CreateImportRequest extends FormRequest
{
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
            'name' => ['required', 'string', 'max:255', 'regex:/^[^\x00-\x1F\x7F]+$/u'],
            'size' => ['required', 'integer', 'min:1', 'max:'.app(ImportLimits::class)->maxFileBytes],
            'format' => ['required', Rule::enum(ImportFormat::class)],
            'target' => ['required', 'array:database,schema,table'],
            'target.database' => ['required', ...self::NAME],
            'target.schema' => ['nullable', ...self::NAME],
            'target.table' => ['nullable', ...self::NAME],
        ];
    }

    public function importFormat(): ImportFormat
    {
        return ImportFormat::from($this->string('format')->toString());
    }

    /**
     * @return array{database: string, schema: string|null, table: string|null}
     */
    public function target(): array
    {
        $schema = $this->input('target.schema');
        $table = $this->input('target.table');

        return [
            'database' => $this->string('target.database')->toString(),
            'schema' => is_string($schema) && $schema !== '' ? $schema : null,
            'table' => $this->importFormat() === ImportFormat::Sql || ! is_string($table) || $table === '' ? null : $table,
        ];
    }
}
