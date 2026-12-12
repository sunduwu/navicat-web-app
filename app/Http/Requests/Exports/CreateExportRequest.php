<?php

declare(strict_types=1);

namespace App\Http\Requests\Exports;

use App\Data\Database\Editor\EditorLimits;
use App\Data\Database\Records\DataLimits;
use App\Data\Export\NewExport;
use App\Enums\ExportEncoding;
use App\Enums\ExportFormat;
use App\Enums\ExportSourceKind;
use App\Enums\FilterOperator;
use App\Enums\SqlExportContent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * POST /api/connections/{connection}/exports
 *
 * { database, schema?, format,
 *   source: { kind: table|rows|tables|query, table?, tables?, sql?, name?, columns?, sort?, filter?, search?, keys? },
 *   options: { … of the format } }
 *
 * Only the shape is checked here; tables, columns and keys are checked against the
 * database by ExportService. Fields of another kind or format are refused, not ignored.
 */
class CreateExportRequest extends FormRequest
{
    private const NAME = ['string', 'max:128', 'regex:/^[^\x00-\x1F\x7F]+$/u'];

    private const MAX_KEY_VALUE_BYTES = 8192;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $kind = $this->kind();
        $format = ExportFormat::tryFrom($this->string('format')->toString());

        return [
            'database' => [$kind === ExportSourceKind::Query ? 'nullable' : 'required', ...self::NAME],
            'schema' => ['nullable', ...self::NAME],
            'format' => ['required', Rule::enum(ExportFormat::class)],
            'source' => ['required', 'array:'.implode(',', ['kind', ...$this->sourceFields($kind)])],
            'source.kind' => ['required', Rule::enum(ExportSourceKind::class)],
            ...$this->sourceRules($kind),
            ...$this->optionRules($kind, $format),
        ];
    }

    private function kind(): ?ExportSourceKind
    {
        $kind = $this->input('source.kind');

        return is_string($kind) ? ExportSourceKind::tryFrom($kind) : null;
    }

    /**
     * @return list<string>
     */
    private function sourceFields(?ExportSourceKind $kind): array
    {
        return match ($kind) {
            ExportSourceKind::Table => ['table', 'columns', 'sort', 'filter', 'search'],
            ExportSourceKind::Rows => ['table', 'columns', 'sort', 'keys'],
            ExportSourceKind::Tables => ['tables'],
            ExportSourceKind::Query => ['sql', 'name'],
            null => [],
        };
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function sourceRules(?ExportSourceKind $kind): array
    {
        if ($kind === ExportSourceKind::Query) {
            return [
                'source.sql' => ['required', 'string', 'max:'.app(EditorLimits::class)->maxScriptBytes],
                'source.name' => ['nullable', 'string', 'max:255'],
            ];
        }

        if ($kind === ExportSourceKind::Tables) {
            return [
                'source.tables' => ['required', 'array', 'list', 'min:1', 'max:10000'],
                'source.tables.*' => ['required', 'distinct:strict', ...self::NAME],
            ];
        }

        // The structure of a table is always whole, so its rows must be too.
        $wholeTable = $this->input('format') === ExportFormat::Sql->value && $this->input('options.content') !== SqlExportContent::Data->value;

        return [
            'source.table' => ['required', ...self::NAME],
            'source.columns' => $wholeTable ? ['prohibited'] : ['sometimes', 'array', 'list', 'min:1', 'max:5000'],
            'source.columns.*' => ['required', 'distinct:strict', ...self::NAME],
            'source.sort' => ['sometimes', 'array', 'list', 'max:10'],
            'source.sort.*' => ['array:column,direction'],
            'source.sort.*.column' => ['required', ...self::NAME],
            'source.sort.*.direction' => ['required', Rule::in(['asc', 'desc'])],
            'source.filter' => ['nullable', 'array:matchAll,conditions'],
            'source.filter.matchAll' => ['sometimes', 'boolean'],
            'source.filter.conditions' => ['sometimes', 'array', 'list', 'max:'.app(DataLimits::class)->maxFilterConditions],
            'source.filter.conditions.*' => ['array:column,operator,value'],
            'source.filter.conditions.*.column' => ['required', ...self::NAME],
            'source.filter.conditions.*.operator' => ['required', Rule::enum(FilterOperator::class)],
            'source.filter.conditions.*.value' => ['nullable', 'string', 'max:1000'],
            'source.search' => ['nullable', 'string', 'max:500'],
            // Each key is checked in after(): there may be thousands.
            'source.keys' => $kind === ExportSourceKind::Rows ? ['required', 'array', 'list', 'min:1'] : ['prohibited'],
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function optionRules(?ExportSourceKind $kind, ?ExportFormat $format): array
    {
        $isQuery = $kind === ExportSourceKind::Query;
        $header = ['sometimes', 'boolean'];
        $encoding = ['sometimes', Rule::enum(ExportEncoding::class)];
        $rules = match ($format) {
            ExportFormat::Csv => [
                'header' => $header,
                'encoding' => $encoding,
                'delimiter' => ['sometimes', Rule::in([',', ';', "\t", '|'])],
                'nullText' => ['sometimes', 'nullable', 'string', 'max:50', 'not_regex:/[\r\n"]/'],
                'protectFormulas' => ['sometimes', 'boolean'],
            ],
            ExportFormat::Txt => ['header' => $header, 'encoding' => $encoding],
            ExportFormat::Json => ['layout' => ['sometimes', Rule::in(['array', 'lines'])]],
            ExportFormat::Sql => [
                'content' => $isQuery ? ['prohibited'] : ['sometimes', Rule::enum(SqlExportContent::class)],
                'dropTables' => $isQuery || $this->input('options.content') === SqlExportContent::Data->value ? ['prohibited'] : ['sometimes', 'boolean'],
                'targetTable' => $isQuery ? ['required', ...self::NAME] : ['prohibited'],
            ],
            ExportFormat::Xlsx => ['header' => $header],
            ExportFormat::Xml, null => [],
        };

        return [
            'options' => ['sometimes', $rules === [] ? 'array' : 'array:'.implode(',', array_keys($rules)), ...($rules === [] ? ['max:0'] : [])],
            ...array_combine(array_map(static fn (string $name): string => 'options.'.$name, array_keys($rules)), array_values($rules)),
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach ((array) $this->input('source.filter.conditions', []) as $index => $condition) {
                $operator = is_array($condition) ? FilterOperator::tryFrom((string) ($condition['operator'] ?? '')) : null;

                if ($operator?->needsValue() === true && ! is_string($condition['value'] ?? null)) {
                    $validator->errors()->add("source.filter.conditions.{$index}.value", 'Enter a value to compare with.');
                }
            }

            foreach ((array) $this->input('source.keys', []) as $index => $key) {
                if (! self::validKey($key)) {
                    $validator->errors()->add("source.keys.{$index}", 'A row key must map column names to text, numbers or booleans.');

                    return;
                }
            }
        }];
    }

    private static function validKey(mixed $key): bool
    {
        if (! is_array($key) || $key === [] || count($key) > 32) {
            return false;
        }

        foreach ($key as $column => $value) {
            if (! is_string($column) || ! is_scalar($value)
                || (is_string($value) && (strlen($value) > self::MAX_KEY_VALUE_BYTES || ! mb_check_encoding($value, 'UTF-8')))) {
                return false;
            }
        }

        return true;
    }

    public function newExport(): NewExport
    {
        /** @var array<string, mixed> $source */
        $source = (array) $this->validated('source');
        $kind = ExportSourceKind::from((string) $source['kind']);
        $name = $source['name'] ?? null;
        $table = $source['table'] ?? null;
        unset($source['kind'], $source['name'], $source['table']);

        if (is_string($table)) {
            $source['tables'] = [$table];
        }

        if ($kind === ExportSourceKind::Rows) {
            $source['keys'] = $this->input('source.keys');
        }

        return new NewExport(
            ExportFormat::from((string) $this->validated('format')),
            $kind,
            ['database' => $this->validated('database'), 'schema' => $this->validated('schema')] + $source,
            (array) ($this->validated('options') ?? []),
            is_string($name) && trim($name) !== '' ? trim($name) : null,
        );
    }
}
