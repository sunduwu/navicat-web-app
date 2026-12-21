<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Records sensitive operations (CLAUDE.md §12, §13.12) in the audit_logs table and in the
 * "audit" log channel.
 *
 * Callers pass identifiers and categories only. As a second line of defence the context
 * keeps scalars only and drops keys that name secrets or bindings. A failed database
 * write never fails the user's operation: the file entry still exists and the failure is
 * logged (without the database error text, which would repeat the bindings).
 */
final class AuditLogger
{
    /** Context keys that are never stored, whatever a caller passes. */
    private const FORBIDDEN_KEYS = ['password', 'secret', 'token', 'private_key', 'passphrase', 'bindings'];

    public function __construct(
        private readonly LoggerInterface $channel,
        private readonly ?Request $request = null,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     */
    public function record(string $action, ?User $user, array $context = []): void
    {
        $context = self::clean($context);
        $ip = $this->request?->ip();

        $this->channel->info($action, $context + ['user_id' => $user?->id, 'ip' => $ip]);

        $connection = $context['connection_id'] ?? null;
        $subjectType = $context['subject_type'] ?? null;
        $subjectId = $context['subject_id'] ?? null;
        unset($context['connection_id'], $context['subject_type'], $context['subject_id']);

        try {
            $entry = new AuditLog;
            $entry->forceFill([
                'occurred_at' => now(),
                'user_id' => $user?->id,
                'action' => substr($action, 0, 64),
                'ip' => $ip,
                'connection_profile_id' => is_numeric($connection) ? (int) $connection : null,
                'subject_type' => is_string($subjectType) ? substr($subjectType, 0, 32) : null,
                'subject_id' => is_numeric($subjectId) ? (int) $subjectId : null,
                'context' => $context,
            ])->save();
        } catch (Throwable $e) {
            $this->channel->error('audit.database_write_failed', ['action' => $action, 'error' => $e::class]);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, scalar|null>
     */
    private static function clean(array $context): array
    {
        $clean = [];
        foreach ($context as $key => $value) {
            if (in_array(strtolower((string) $key), self::FORBIDDEN_KEYS, true)) {
                continue;
            }
            if ($value === null || is_scalar($value)) {
                $clean[(string) $key] = $value;
            }
        }

        return $clean;
    }
}
