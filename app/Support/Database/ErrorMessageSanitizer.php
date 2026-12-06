<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Data\Database\Connection\ConnectionConfig;

/**
 * Makes engine error messages safe to show to users and to log: removes secrets that
 * drivers sometimes echo back (DSNs, connection URIs, the password itself) and bounds
 * the length. Every driver passes engine messages through this before throwing.
 */
final class ErrorMessageSanitizer
{
    private const MAX_LENGTH = 1000;

    public function sanitize(string $message, ?ConnectionConfig $config = null): string
    {
        foreach ($this->secretsOf($config) as $secret) {
            $message = str_replace($secret, '[redacted]', $message);
        }

        $message = (string) preg_replace(
            [
                '~(\b[a-z][a-z0-9+.-]*://)[^\s/@:]+:[^\s/@]+@~i',                   // scheme://user:pass@
                '~\b(password|passwd|pwd|pass|passphrase)\s*=\s*("[^"]*"|\'[^\']*\'|[^;\s]+)~i', // key=value secrets
            ],
            ['$1[redacted]@', '$1=[redacted]'],
            $message,
        );

        $message = trim((string) preg_replace('/\s+/u', ' ', $message));

        if (mb_strlen($message) > self::MAX_LENGTH) {
            $message = mb_substr($message, 0, self::MAX_LENGTH).'…';
        }

        return $message === '' ? 'The database server returned an error.' : $message;
    }

    /**
     * @return list<string>
     */
    private function secretsOf(?ConnectionConfig $config): array
    {
        if ($config === null) {
            return [];
        }

        // Ignore very short secrets: replacing e.g. "a" would mangle the whole message.
        return array_values(array_filter(
            [$config->password(), $config->ssh?->password(), $config->ssh?->passphrase()],
            static fn (?string $secret): bool => $secret !== null && strlen($secret) >= 4,
        ));
    }
}
