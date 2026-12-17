<?php

declare(strict_types=1);

namespace App\Http\Requests\Imports;

use App\Data\Import\ColumnMapping;
use App\Data\Import\ImportLimits;
use App\Data\Import\ImportPlan;
use App\Enums\DuplicateAction;
use App\Enums\ImportDateOrder;
use App\Enums\ImportFormat;
use App\Models\DataImport;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The user's choices for an import of rows. An SQL file has none. The service checks
 * them against the inspection.
 */
class StartImportRequest extends FormRequest
{
    public const MAX_BAD_ROWS = 100000;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        if ($this->isSql()) {
            return [];
        }

        return [
            'mappings' => ['required', 'array', 'min:1', 'max:'.ImportLimits::MAX_COLUMNS],
            'mappings.*' => ['array:field,column'],
            'mappings.*.field' => ['required', 'string', 'max:1024'],
            'mappings.*.column' => ['required', 'string', 'max:255'],
            'newTable' => ['nullable', 'array:definition,planHash'],
            'newTable.definition' => ['required_with:newTable', 'array'],
            'newTable.planHash' => ['required_with:newTable', 'string', 'size:64'],
            'duplicates' => ['required', Rule::enum(DuplicateAction::class)],
            'key' => ['nullable', 'array', 'max:32'],
            'key.*' => ['string', 'max:255'],
            'badRows' => ['required', Rule::in(['stop', 'skip'])],
            'maxBadRows' => ['required', 'integer', 'min:1', 'max:'.self::MAX_BAD_ROWS],
            'dateOrder' => ['required', Rule::enum(ImportDateOrder::class)],
            'acceptNoRollback' => ['sometimes', 'boolean'],
        ];
    }

    public function isSql(): bool
    {
        $import = $this->route('import');

        return $import instanceof DataImport && $import->format === ImportFormat::Sql;
    }

    /**
     * Without the reader options, which the service takes from the inspection.
     */
    public function plan(): ImportPlan
    {
        if ($this->isSql()) {
            return new ImportPlan;
        }

        /** @var list<array{field: string, column: string}> $mappings */
        $mappings = $this->input('mappings');
        /** @var array{definition: array<string, mixed>, planHash: string}|null $newTable */
        $newTable = $this->input('newTable');
        /** @var list<string>|null $key */
        $key = $this->input('key');
        $duplicates = DuplicateAction::from($this->string('duplicates')->toString());

        return new ImportPlan(
            mappings: array_map(static fn (array $mapping): ColumnMapping => new ColumnMapping($mapping['field'], $mapping['column']), $mappings),
            newTable: $newTable,
            duplicates: $duplicates,
            key: $duplicates === DuplicateAction::Report ? null : $key,
            skipBadRows: $this->input('badRows') === 'skip',
            maxBadRows: $this->integer('maxBadRows'),
            dateOrder: ImportDateOrder::from($this->string('dateOrder')->toString()),
        );
    }
}
