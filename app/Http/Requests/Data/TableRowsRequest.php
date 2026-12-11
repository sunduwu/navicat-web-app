<?php

declare(strict_types=1);

namespace App\Http\Requests\Data;

use App\Data\Database\Query\FilterCondition;
use App\Data\Database\Query\RowFilter;
use App\Data\Database\Query\SortClause;
use App\Data\Database\Query\TableDataRequest;
use App\Data\Database\Records\DataLimits;
use App\Enums\FilterOperator;
use App\Enums\SortDirection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * POST /api/connections/{connection}/data/rows and …/data/count
 *
 * Column names are checked against the table by the driver; filter values and the
 * search text are bound parameters.
 */
class TableRowsRequest extends FormRequest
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
        $limits = app(DataLimits::class);
        $operators = array_map(static fn (FilterOperator $operator): string => $operator->value, FilterOperator::cases());

        return [
            ...$this->tableRules(),
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000000'],
            'perPage' => ['sometimes', 'integer', 'min:1', 'max:'.$limits->maxPageSize],
            'sort' => ['sometimes', 'array', 'max:10'],
            'sort.*' => ['array:column,direction'],
            'sort.*.column' => ['required', ...self::$name],
            'sort.*.direction' => ['required', Rule::in(['asc', 'desc'])],
            'filter' => ['nullable', 'array:matchAll,conditions'],
            'filter.matchAll' => ['sometimes', 'boolean'],
            'filter.conditions' => ['sometimes', 'array', 'max:'.$limits->maxFilterConditions],
            'filter.conditions.*' => ['array:column,operator,value'],
            'filter.conditions.*.column' => ['required', ...self::$name],
            'filter.conditions.*.operator' => ['required', Rule::in($operators)],
            'filter.conditions.*.value' => ['nullable', 'string', 'max:1000'],
            'search' => ['nullable', 'string', 'max:500'],
            'refresh' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $conditions = $this->input('filter.conditions');

            if (! is_array($conditions)) {
                return;
            }

            foreach ($conditions as $index => $condition) {
                $operator = is_array($condition) ? FilterOperator::tryFrom((string) ($condition['operator'] ?? '')) : null;

                if ($operator?->needsValue() === true && ! is_string($condition['value'] ?? null)) {
                    $validator->errors()->add("filter.conditions.{$index}.value", 'Enter a value to compare with.');
                }
            }
        }];
    }

    public function dataRequest(): TableDataRequest
    {
        $limits = app(DataLimits::class);
        $sort = (array) ($this->validated('sort') ?? []);

        return new TableDataRequest(
            page: $this->filled('page') ? $this->integer('page') : 1,
            perPage: $this->filled('perPage') ? $this->integer('perPage') : $limits->defaultPageSize,
            orderBy: array_values(array_map(static fn (array $clause): SortClause => new SortClause(
                (string) $clause['column'],
                SortDirection::from((string) $clause['direction']),
            ), $sort)),
            filter: $this->filter(),
            search: $this->search(),
        );
    }

    public function filter(): ?RowFilter
    {
        $filter = $this->validated('filter');

        if (! is_array($filter) || ! is_array($filter['conditions'] ?? null) || $filter['conditions'] === []) {
            return null;
        }

        return new RowFilter(
            array_values(array_map(static function (array $condition): FilterCondition {
                $operator = FilterOperator::from((string) $condition['operator']);

                return new FilterCondition(
                    (string) $condition['column'],
                    $operator,
                    $operator->needsValue() ? (string) $condition['value'] : null,
                );
            }, $filter['conditions'])),
            (bool) ($filter['matchAll'] ?? true),
        );
    }

    public function search(): ?string
    {
        $search = $this->validated('search');

        return is_string($search) && trim($search) !== '' ? $search : null;
    }

    public function refresh(): bool
    {
        return $this->boolean('refresh');
    }
}
