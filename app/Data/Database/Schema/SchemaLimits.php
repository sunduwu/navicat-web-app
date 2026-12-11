<?php

declare(strict_types=1);

namespace App\Data\Database\Schema;

/**
 * Size limits on what one table designer save may contain (config database-connections.schema).
 */
final readonly class SchemaLimits
{
    public function __construct(
        public int $maxColumns = 1000,
        public int $maxIndexes = 256,
        public int $maxForeignKeys = 256,
    ) {}

    /**
     * @param  array<array-key, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        $int = static fn (mixed $value, int $default): int => is_numeric($value) && (int) $value > 0 ? (int) $value : $default;

        return new self(
            maxColumns: $int($config['max_columns'] ?? null, 1000),
            maxIndexes: $int($config['max_indexes'] ?? null, 256),
            maxForeignKeys: $int($config['max_foreign_keys'] ?? null, 256),
        );
    }
}
