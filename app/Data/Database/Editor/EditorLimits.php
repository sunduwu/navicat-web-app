<?php

declare(strict_types=1);

namespace App\Data\Database\Editor;

/**
 * Server-side limits of the SQL editor (config/database-connections.php "editor").
 */
final readonly class EditorLimits
{
    public function __construct(
        public int $maxScriptBytes = 1048576,
        public int $maxStatements = 500,
        public int $maxResultSets = 20,
        public int $maxTotalRows = 100000,
        public int $historyLimit = 1000,
        public int $historySqlBytes = 65536,
        public int $savedQueriesLimit = 500,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        $int = static fn (mixed $value, int $default): int => is_numeric($value) && (int) $value > 0 ? (int) $value : $default;

        return new self(
            maxScriptBytes: $int($config['max_script_bytes'] ?? null, 1048576),
            maxStatements: $int($config['max_statements'] ?? null, 500),
            maxResultSets: $int($config['max_result_sets'] ?? null, 20),
            maxTotalRows: $int($config['max_total_rows'] ?? null, 100000),
            historyLimit: $int($config['history_limit'] ?? null, 1000),
            historySqlBytes: $int($config['history_sql_bytes'] ?? null, 65536),
            savedQueriesLimit: $int($config['saved_queries_limit'] ?? null, 500),
        );
    }
}
