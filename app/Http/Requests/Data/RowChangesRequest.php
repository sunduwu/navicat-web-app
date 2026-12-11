<?php

declare(strict_types=1);

namespace App\Http\Requests\Data;

use App\Data\Database\Records\DataLimits;
use App\Data\Database\Records\RowChange;
use App\Enums\RowChangeType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * POST /api/connections/{connection}/data/changes
 *
 * { database, schema, table, dryRun, changes: [
 *     { type: "insert", values: {column: value} },
 *     { type: "update", key: {column: value}, values: {column: value} },
 *     { type: "delete", key: {column: value} } ] }
 *
 * Values are strings, numbers, booleans or null. Whether the columns exist, may be
 * written and form the table's key is checked by TableDataService.
 */
class RowChangesRequest extends FormRequest
{
    use TableLocation;

    /** Largest single value (bytes): cells are edited as text in the grid. */
    private const MAX_VALUE_BYTES = 1048576;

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

        return [
            ...$this->tableRules(),
            'dryRun' => ['sometimes', 'boolean'],
            'changes' => ['required', 'array', 'min:1', 'max:'.$limits->maxChanges],
            'changes.*' => ['array:type,key,values'],
            'changes.*.type' => ['required', Rule::in(array_map(static fn (RowChangeType $type): string => $type->value, RowChangeType::cases()))],
            'changes.*.key' => ['sometimes', 'array', 'max:32'],
            'changes.*.values' => ['sometimes', 'array', 'max:1000'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $changes = $this->input('changes');

            if (! is_array($changes)) {
                return;
            }

            foreach ($changes as $index => $change) {
                if (! is_array($change)) {
                    continue;
                }

                $type = RowChangeType::tryFrom((string) ($change['type'] ?? ''));
                $key = $change['key'] ?? [];
                $values = $change['values'] ?? [];
                $fail = static fn (string $message) => $validator->errors()->add("changes.{$index}", $message);

                if ($type !== RowChangeType::Insert && ($key === [] || ! is_array($key))) {
                    $fail('Updates and deletes need the row key.');
                } elseif ($type === RowChangeType::Insert && $key !== []) {
                    $fail('A new row has no key.');
                } elseif ($type === RowChangeType::Update && $values === []) {
                    $fail('An update needs at least one value.');
                } elseif ($type === RowChangeType::Delete && $values !== []) {
                    $fail('A delete has no values.');
                }

                foreach (['key' => $key, 'values' => $values] as $part => $entries) {
                    if (is_array($entries) && ! $this->validEntries($entries)) {
                        $fail(sprintf('The %s must map column names to text, numbers, booleans or null (at most %d KB each).', $part, intdiv(self::MAX_VALUE_BYTES, 1024)));
                    }
                }
            }
        }];
    }

    /**
     * @param  array<mixed>  $entries
     */
    private function validEntries(array $entries): bool
    {
        foreach ($entries as $column => $value) {
            if (! is_string($column) || $column === '' || strlen($column) > 128 || preg_match('/[\x00-\x1F\x7F]/', $column) === 1) {
                return false;
            }

            if (! ($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value))) {
                return false;
            }

            if (is_string($value) && (strlen($value) > self::MAX_VALUE_BYTES || ! mb_check_encoding($value, 'UTF-8'))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<RowChange>
     */
    public function changes(): array
    {
        /** @var list<array{type: string, key?: array<string, scalar|null>, values?: array<string, scalar|null>}> $changes */
        $changes = $this->validated('changes');

        return array_map(static fn (array $change): RowChange => new RowChange(
            RowChangeType::from($change['type']),
            $change['key'] ?? [],
            $change['values'] ?? [],
        ), $changes);
    }

    public function dryRun(): bool
    {
        return $this->boolean('dryRun');
    }
}
