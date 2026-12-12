<?php

declare(strict_types=1);

namespace App\Data\Export;

use App\Data\Database\Metadata\TableReference;
use App\Data\Database\Query\FilterCondition;
use App\Data\Database\Query\RowFilter;
use App\Data\Database\Query\SortClause;
use App\Data\Database\Query\TableDataRequest;
use App\Enums\ExportSourceKind;
use App\Enums\FilterOperator;
use App\Enums\SortDirection;

/**
 * What an export reads, as stored (encrypted) in data_exports.source.
 */
final readonly class ExportSource
{
    /**
     * @param  list<TableReference>  $tables  Empty for a query.
     * @param  list<array<string, scalar>>  $keys  The chosen rows' keys (kind "rows").
     */
    public function __construct(
        public ExportSourceKind $kind,
        public ?string $database,
        public array $tables = [],
        public TableDataRequest $request = new TableDataRequest,
        public array $keys = [],
        public ?string $sql = null,
    ) {}

    /**
     * @param  array<string, mixed>  $source  {database, schema, tables, columns, sort, filter, search, keys, sql}, validated when it was stored.
     */
    public static function fromArray(ExportSourceKind $kind, array $source): self
    {
        $text = static fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;
        $database = $text($source['database'] ?? null);
        $schema = $text($source['schema'] ?? null);

        return new self(
            $kind,
            $database,
            array_map(static fn (mixed $name): TableReference => new TableReference((string) $name, $schema, $database), array_values((array) ($source['tables'] ?? []))),
            new TableDataRequest(
                orderBy: array_map(
                    static fn (array $clause): SortClause => new SortClause((string) $clause['column'], SortDirection::from((string) $clause['direction'])),
                    array_values((array) ($source['sort'] ?? [])),
                ),
                columns: is_array($source['columns'] ?? null) ? array_map('strval', array_values($source['columns'])) : null,
                filter: self::filter($source['filter'] ?? null),
                search: $text($source['search'] ?? null),
            ),
            array_values((array) ($source['keys'] ?? [])),
            $text($source['sql'] ?? null),
        );
    }

    private static function filter(mixed $filter): ?RowFilter
    {
        if (! is_array($filter) || ! is_array($filter['conditions'] ?? null) || $filter['conditions'] === []) {
            return null;
        }

        return new RowFilter(
            array_map(static function (array $condition): FilterCondition {
                $operator = FilterOperator::from((string) $condition['operator']);

                return new FilterCondition((string) $condition['column'], $operator, $operator->needsValue() ? (string) ($condition['value'] ?? '') : null);
            }, array_values($filter['conditions'])),
            (bool) ($filter['matchAll'] ?? true),
        );
    }
}
