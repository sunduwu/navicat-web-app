<?php

declare(strict_types=1);

namespace App\Data\Import;

use App\Enums\DuplicateAction;
use App\Enums\ImportDateOrder;

/**
 * What the user chose before starting an import. Checked by the service against the
 * inspection; the worker checks the table again.
 */
final readonly class ImportPlan
{
    /**
     * @param  list<ColumnMapping>  $mappings
     * @param  string|null  $tableVersion  ImportTable::version() of the table the mapping was made for; null for a new table.
     * @param  array{definition: array<string, mixed>, planHash: string}|null  $newTable  A table to create first, as the designer's preview showed it.
     * @param  list<string>|null  $key  The key that tells duplicates; null when they are reported.
     * @param  array<string, mixed>  $reader  The options the file was inspected with.
     */
    public function __construct(
        public array $mappings = [],
        public ?string $tableVersion = null,
        public ?array $newTable = null,
        public DuplicateAction $duplicates = DuplicateAction::Report,
        public ?array $key = null,
        public bool $skipBadRows = false,
        public int $maxBadRows = 1000,
        public ImportDateOrder $dateOrder = ImportDateOrder::Iso,
        public array $reader = [],
    ) {}

    /**
     * @param  array<array-key, mixed>  $data  As toArray() wrote it.
     */
    public static function fromArray(array $data): self
    {
        $mappings = [];

        foreach (is_array($data['mappings'] ?? null) ? $data['mappings'] : [] as $mapping) {
            if (is_array($mapping) && is_string($mapping['field'] ?? null) && is_string($mapping['column'] ?? null)) {
                $mappings[] = new ColumnMapping($mapping['field'], $mapping['column']);
            }
        }

        $newTable = $data['newTable'] ?? null;
        $key = $data['key'] ?? null;

        return new self(
            mappings: $mappings,
            tableVersion: is_string($data['tableVersion'] ?? null) ? $data['tableVersion'] : null,
            newTable: is_array($newTable) && is_array($newTable['definition'] ?? null) && is_string($newTable['planHash'] ?? null)
                ? ['definition' => $newTable['definition'], 'planHash' => $newTable['planHash']]
                : null,
            duplicates: DuplicateAction::tryFrom((string) ($data['duplicates'] ?? '')) ?? DuplicateAction::Report,
            key: is_array($key) ? array_values(array_map('strval', $key)) : null,
            skipBadRows: (bool) ($data['skipBadRows'] ?? false),
            maxBadRows: max(1, (int) ($data['maxBadRows'] ?? 1000)),
            dateOrder: ImportDateOrder::tryFrom((string) ($data['dateOrder'] ?? '')) ?? ImportDateOrder::Iso,
            reader: is_array($data['reader'] ?? null) ? $data['reader'] : [],
        );
    }

    /**
     * @return array{mappings: list<array{field: string, column: string}>, tableVersion: string|null, newTable: array{definition: array<string, mixed>, planHash: string}|null, duplicates: string, key: list<string>|null, skipBadRows: bool, maxBadRows: int, dateOrder: string, reader: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'mappings' => array_map(static fn (ColumnMapping $mapping): array => ['field' => $mapping->field, 'column' => $mapping->column], $this->mappings),
            'tableVersion' => $this->tableVersion,
            'newTable' => $this->newTable,
            'duplicates' => $this->duplicates->value,
            'key' => $this->key,
            'skipBadRows' => $this->skipBadRows,
            'maxBadRows' => $this->maxBadRows,
            'dateOrder' => $this->dateOrder->value,
            'reader' => $this->reader,
        ];
    }
}
