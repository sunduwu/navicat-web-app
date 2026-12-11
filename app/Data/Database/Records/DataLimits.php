<?php

declare(strict_types=1);

namespace App\Data\Database\Records;

/**
 * Server-side limits of the table data viewer (config/database-connections.php "data").
 */
final readonly class DataLimits
{
    public function __construct(
        public int $defaultPageSize = 500,
        public int $maxPageSize = 5000,
        public int $maxChanges = 1000,
        public int $maxFilterConditions = 20,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        $int = static fn (mixed $value, int $default): int => is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
        $max = $int($config['max_page_size'] ?? null, 5000);

        return new self(
            defaultPageSize: min($max, $int($config['default_page_size'] ?? null, 500)),
            maxPageSize: $max,
            maxChanges: $int($config['max_changes'] ?? null, 1000),
            maxFilterConditions: $int($config['max_filter_conditions'] ?? null, 20),
        );
    }
}
