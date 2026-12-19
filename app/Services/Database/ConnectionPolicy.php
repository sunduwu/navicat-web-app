<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Contracts\Network\HostResolverInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\SshTunnelConfig;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\ConnectionNotAllowedException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Decides whether the server may open a given connection (CLAUDE.md §13.6–7).
 *
 * Network engines: the host must be a syntactically valid hostname or IP, and EVERY
 * address it resolves to must be allowed (a single blocked record rejects the host, so a
 * name cannot mix a public and a metadata address). The validated address is returned in
 * the config so drivers connect to exactly what was checked (DNS-rebinding defence).
 *
 * File engines (SQLite): the file must live inside a configured directory and must not
 * be the application's own database.
 */
final class ConnectionPolicy
{
    /** Never reachable, regardless of configuration. */
    private const ALWAYS_BLOCKED = [
        '0.0.0.0/8',           // "this network"
        '169.254.0.0/16',      // link-local, incl. AWS/GCP/Azure/OCI metadata 169.254.169.254
        '100.100.100.200/32',  // Alibaba Cloud metadata
        '224.0.0.0/4',         // multicast
        '240.0.0.0/4',         // reserved + broadcast
        '::/128',
        'fe80::/10',           // IPv6 link-local
        'fd00:ec2::254/128',   // AWS IMDS over IPv6
        'ff00::/8',            // IPv6 multicast
        '64:ff9b::/96',        // NAT64 (could embed a blocked IPv4)
    ];

    private const LOOPBACK = ['127.0.0.0/8', '::1/128'];

    private const PRIVATE = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', 'fc00::/7'];

    /**
     * @param  array{allow_loopback?: bool, allow_private?: bool, allowed_cidrs?: list<string>, blocked_cidrs?: list<string>, allowed_ports?: list<int>}  $network
     * @param  list<string>  $sqliteAllowedPaths  Directories SQLite files may be opened from.
     * @param  list<string>  $protectedFiles  Files that may never be opened (the application database).
     * @param  list<int>  $sshAllowedPorts  Ports an SSH server may listen on.
     */
    public function __construct(
        private readonly HostResolverInterface $resolver,
        private readonly array $network,
        private readonly array $sqliteAllowedPaths,
        private readonly array $protectedFiles = [],
        private readonly array $sshAllowedPorts = [22],
    ) {}

    /**
     * Rules for a connection through an SSH tunnel.
     *
     * The SSH server is checked like a database host (resolved, every address allowed,
     * the address pinned). The database behind it is reached by the SSH server, so its
     * name is not resolved here; but its port must pass the port rule, and an IP literal
     * must not be a metadata, link-local or reserved address, or in blocked_cidrs.
     * Loopback and private addresses are allowed there: reaching the bastion's own
     * network is the point of the tunnel.
     *
     * @return array{0: SshTunnelConfig, 1: ConnectionConfig} The SSH settings with the checked address, and the target config.
     *
     * @throws ConnectionNotAllowedException
     * @throws ConnectionFailedException When the SSH host cannot be resolved.
     */
    public function authorizeSsh(SshTunnelConfig $ssh, ConnectionConfig $target): array
    {
        if ($ssh->port < 1 || $ssh->port > 65535 || ! in_array($ssh->port, $this->sshAllowedPorts, true)) {
            throw new ConnectionNotAllowedException(sprintf('SSH port %d is not allowed by the server policy.', $ssh->port));
        }

        $address = $this->authorizeHost($ssh->host);

        $this->authorizePort($target->effectivePort());
        $host = trim((string) $target->host);

        if (! $this->isValidHost($host)) {
            throw new ConnectionNotAllowedException('The host name is not valid.');
        }

        $literal = $this->normalize($host);

        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            $reason = match (true) {
                IpUtils::checkIp($literal, self::ALWAYS_BLOCKED) => 'link-local, metadata and reserved addresses are blocked',
                IpUtils::checkIp($literal, $this->network['blocked_cidrs'] ?? []) => 'the address is blocked by the server policy',
                default => null,
            };

            if ($reason !== null) {
                throw new ConnectionNotAllowedException(sprintf('Connections to "%s" are not allowed: %s.', $host, $reason));
            }
        } elseif (preg_match('/(?:^|\.)(?:0x[0-9a-f]*|[0-9]+)$/i', $literal) === 1) {
            // The SSH server resolves this name, and its resolver reads "2852039166",
            // "0xa9fea9fe" or "0251.0376.0251.0376" as IPv4 addresses (inet_aton), which
            // the check above would not see. No real host name ends in a numeric label.
            throw new ConnectionNotAllowedException(sprintf('Connections to "%s" are not allowed: write the address behind the SSH tunnel as a dotted IP address or a host name.', $host));
        }

        return [$ssh->withResolvedAddress($address), $target->withResolvedAddress(null)];
    }

    /**
     * @return ConnectionConfig The config, normalised (validated address / canonical file path).
     *
     * @throws ConnectionNotAllowedException
     * @throws ConnectionFailedException When the host cannot be resolved.
     */
    public function authorize(ConnectionConfig $config): ConnectionConfig
    {
        if ($config->type->isFileBased()) {
            return $config->withFilePath($this->authorizeFile($config->filePath));
        }

        $this->authorizePort($config->effectivePort());

        return $config->withResolvedAddress($this->authorizeHost($config->host));
    }

    private function authorizePort(?int $port): void
    {
        if ($port === null || $port < 1 || $port > 65535) {
            throw new ConnectionNotAllowedException('The port must be between 1 and 65535.');
        }

        $allowed = $this->network['allowed_ports'] ?? [];

        if ($allowed !== [] && ! in_array($port, $allowed, true)) {
            throw new ConnectionNotAllowedException(sprintf('Port %d is not allowed by the server policy.', $port));
        }
    }

    private function authorizeHost(?string $host): string
    {
        $host = trim((string) $host);

        if (! $this->isValidHost($host)) {
            throw new ConnectionNotAllowedException('The host name is not valid.');
        }

        $addresses = $this->resolver->resolve($host);

        if ($addresses === []) {
            throw new ConnectionFailedException(sprintf('The host "%s" could not be resolved.', $host));
        }

        foreach ($addresses as $address) {
            $reason = $this->blockReason($this->normalize($address));

            if ($reason !== null) {
                throw new ConnectionNotAllowedException(sprintf(
                    'Connections to "%s" are not allowed: %s.',
                    $host,
                    $reason,
                ));
            }
        }

        return $this->normalize($addresses[0]);
    }

    private function isValidHost(string $host): bool
    {
        if ($host === '' || strlen($host) > 253) {
            return false;
        }

        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        // RFC 1123 hostname. Rejects characters such as ';', '=', '/', whitespace that
        // could otherwise inject parameters into a driver DSN.
        return preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*\.?$/i', $host) === 1;
    }

    /**
     * Convert IPv4-mapped IPv6 (::ffff:a.b.c.d, ::ffff:a9fe:a9fe) to plain IPv4 so the
     * IPv4 rules apply to it.
     */
    private function normalize(string $address): string
    {
        $address = trim($address, '[]');
        $packed = @inet_pton($address);

        if ($packed !== false && strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return $address;
    }

    private function blockReason(string $address): ?string
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return 'the address is invalid';
        }

        if (IpUtils::checkIp($address, self::ALWAYS_BLOCKED)) {
            return 'link-local, metadata and reserved addresses are blocked';
        }

        if (IpUtils::checkIp($address, $this->network['blocked_cidrs'] ?? [])) {
            return 'the address is blocked by the server policy';
        }

        $allowList = $this->network['allowed_cidrs'] ?? [];

        if ($allowList !== []) {
            return IpUtils::checkIp($address, $allowList) ? null : 'the address is outside the allowed networks';
        }

        if (IpUtils::checkIp($address, self::LOOPBACK) && ! ($this->network['allow_loopback'] ?? false)) {
            return 'loopback addresses are blocked';
        }

        if (IpUtils::checkIp($address, self::PRIVATE) && ! ($this->network['allow_private'] ?? true)) {
            return 'private network addresses are blocked';
        }

        return null;
    }

    private function authorizeFile(?string $path): string
    {
        $path = trim((string) $path);

        if ($path === '' || $path === ':memory:' || str_contains($path, "\0") || str_contains($path, '://') || str_starts_with($path, 'file:')) {
            throw new ConnectionNotAllowedException('A database file path inside an allowed directory is required.');
        }

        $canonical = $this->canonicalPath($path);

        if ($canonical === null) {
            throw new ConnectionNotAllowedException('The database file directory does not exist.');
        }

        foreach ($this->protectedFiles as $protected) {
            $protectedPath = realpath($protected);

            if ($protectedPath !== false && $this->samePath($protectedPath, $canonical)) {
                throw new ConnectionNotAllowedException('The application database cannot be opened as a user connection.');
            }
        }

        foreach ($this->sqliteAllowedPaths as $directory) {
            $root = realpath($directory);

            if ($root !== false && $this->isInside($canonical, $root)) {
                return $canonical;
            }
        }

        throw new ConnectionNotAllowedException('SQLite files must be located inside an allowed directory.');
    }

    /**
     * Resolve symlinks and ".." for an existing file, or for the parent directory of a
     * file that does not exist yet.
     */
    private function canonicalPath(string $path): ?string
    {
        $real = realpath($path);

        if ($real !== false) {
            return $real;
        }

        $directory = realpath(dirname($path));

        return $directory === false ? null : $directory.DIRECTORY_SEPARATOR.basename($path);
    }

    private function isInside(string $path, string $root): bool
    {
        $root = rtrim($root, '\\/').DIRECTORY_SEPARATOR;

        return PHP_OS_FAMILY === 'Windows'
            ? str_starts_with(strtolower($path), strtolower($root))
            : str_starts_with($path, $root);
    }

    private function samePath(string $a, string $b): bool
    {
        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($a, $b) === 0 : $a === $b;
    }
}
