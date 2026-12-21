<?php

declare(strict_types=1);

namespace App\Drivers\Oracle;

use InvalidArgumentException;

/**
 * Builds the Oracle connect descriptor (Phase 8C, spec §2).
 *
 * Always the full descriptor form, never EZConnect, so the client's connect timeouts can
 * be set. Every value put into it is checked here again (after the request validator):
 * a "(", ")", "=" or space would let a value add an ADDRESS or SOURCE_ROUTE and reach a
 * host the connection policy never approved.
 */
final class OracleConnectDescriptor
{
    /** A service name or SID: a plain name, never descriptor syntax (parentheses, "=", spaces, quotes). */
    public const NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9_$#.\-]{0,127}\z/';

    private const HOST_PATTERN = '/^(?!-)[A-Za-z0-9.\-]{1,253}\z/';

    /**
     * @param  string  $host  The address the connection policy resolved (or the tunnel's local end).
     * @param  bool  $sid  Whether $name is a SID rather than a service name.
     *
     * @throws InvalidArgumentException When a value is not plain.
     */
    public static function build(string $host, int $port, string $name, bool $sid, int $timeoutSeconds): string
    {
        $ip = filter_var($host, FILTER_VALIDATE_IP) !== false;

        if (! $ip && preg_match(self::HOST_PATTERN, $host) !== 1) {
            throw new InvalidArgumentException('The Oracle host is not a plain host name or address.');
        }

        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('The Oracle port is out of range.');
        }

        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException('The Oracle service name or SID is not a plain name.');
        }

        $timeout = max(1, $timeoutSeconds);

        return sprintf(
            '(DESCRIPTION=(CONNECT_TIMEOUT=%1$d)(TRANSPORT_CONNECT_TIMEOUT=%1$d)(RETRY_COUNT=0)(ADDRESS=(PROTOCOL=TCP)(HOST=%2$s)(PORT=%3$d))(CONNECT_DATA=(%4$s=%5$s)))',
            $timeout,
            $host,
            $port,
            $sid ? 'SID' : 'SERVICE_NAME',
            $name,
        );
    }

    public static function dsn(string $descriptor): string
    {
        return 'oci:dbname='.$descriptor.';charset=AL32UTF8';
    }
}
