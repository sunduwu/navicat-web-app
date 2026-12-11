<?php

declare(strict_types=1);

namespace App\Data\Database\Records;

use App\Enums\RowChangeType;
use InvalidArgumentException;

/**
 * One pending edit from the table data viewer.
 *
 * - insert: values (column => value); columns left out get their default;
 * - update: key (column => original value) identifies the row, values are the new ones;
 * - delete: key identifies the row.
 *
 * Column names are checked against the table by the caller and quoted by the driver;
 * values are always bound.
 */
final readonly class RowChange
{
    /**
     * @param  array<string, scalar|null>  $key
     * @param  array<string, scalar|null>  $values
     */
    public function __construct(
        public RowChangeType $type,
        public array $key = [],
        public array $values = [],
    ) {
        if ($type !== RowChangeType::Insert && $key === []) {
            throw new InvalidArgumentException('Updates and deletes need the row key.');
        }

        if ($type === RowChangeType::Update && $values === []) {
            throw new InvalidArgumentException('An update needs at least one value.');
        }

        if ($type === RowChangeType::Delete && $values !== []) {
            throw new InvalidArgumentException('A delete has no values.');
        }
    }

    /**
     * @param  array<string, scalar|null>  $values
     */
    public static function insert(array $values): self
    {
        return new self(RowChangeType::Insert, [], $values);
    }

    /**
     * @param  array<string, scalar|null>  $key
     * @param  array<string, scalar|null>  $values
     */
    public static function update(array $key, array $values): self
    {
        return new self(RowChangeType::Update, $key, $values);
    }

    /**
     * @param  array<string, scalar|null>  $key
     */
    public static function delete(array $key): self
    {
        return new self(RowChangeType::Delete, $key);
    }
}
