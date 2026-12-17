<?php

declare(strict_types=1);

namespace App\Http\Requests\Imports;

use App\Enums\ExportEncoding;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * How to read the uploaded file. Options a format does not use are ignored.
 */
class InspectImportRequest extends FormRequest
{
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
            // One character that cannot start a quoted field or end a line.
            'delimiter' => ['sometimes', 'string', 'size:1', Rule::notIn(['"', "'", "\r", "\n"])],
            'header' => ['sometimes', 'boolean'],
            'encoding' => ['sometimes', Rule::enum(ExportEncoding::class)],
            'nullText' => ['sometimes', 'nullable', 'string', 'max:32'],
            'undoFormulaProtection' => ['sometimes', 'boolean'],
            'sheet' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array{delimiter: string, header: bool, encoding: string, nullText: string, undoFormulaProtection: bool, sheet: string|null}
     */
    public function options(): array
    {
        $sheet = $this->input('sheet');

        return [
            'delimiter' => $this->has('delimiter') ? $this->string('delimiter')->toString() : ',',
            'header' => $this->has('header') ? $this->boolean('header') : true,
            'encoding' => $this->has('encoding') ? $this->string('encoding')->toString() : ExportEncoding::Utf8->value,
            'nullText' => $this->string('nullText')->toString(),
            'undoFormulaProtection' => $this->boolean('undoFormulaProtection'),
            'sheet' => is_string($sheet) && $sheet !== '' ? $sheet : null,
        ];
    }
}
