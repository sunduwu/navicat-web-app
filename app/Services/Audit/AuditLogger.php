<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Models\User;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;

/**
 * Writes sensitive operations to the "audit" log channel (CLAUDE.md §12, §13.12).
 *
 * Callers pass identifiers and categories only: never passwords, connection strings,
 * SQL bindings or raw driver messages. The database-backed audit log arrives in Phase 9.
 */
final class AuditLogger
{
    public function __construct(
        private readonly LoggerInterface $channel,
        private readonly ?Request $request = null,
    ) {}

    /**
     * @param  array<string, scalar|null>  $context
     */
    public function record(string $action, ?User $user, array $context = []): void
    {
        $this->channel->info($action, $context + [
            'user_id' => $user?->id,
            'ip' => $this->request?->ip(),
        ]);
    }
}
