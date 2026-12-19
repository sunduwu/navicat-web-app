<?php

declare(strict_types=1);

namespace App\Services\Database\Ssh;

use App\Data\Database\Connection\SshTunnelConfig;
use InvalidArgumentException;

/**
 * The argument lists given to the OpenSSH client (never a shell command line).
 *
 * Nothing the user typed can become an option: every value is checked (no leading "-",
 * no spaces or separators) and the host comes after "--". No secret is ever an argument:
 * a key is a file, a password or passphrase reaches ssh through SSH_ASKPASS.
 *
 * Every option that could read the user's files or run something is pinned: an empty
 * config file (-F), only the temporary known_hosts holding the pinned key, no agent, no
 * proxy or local command, no control socket.
 */
final class SshCommand
{
    /** A host name or IP address with nothing ssh could read as an option or separator. */
    private const HOST_PATTERN = '/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$|^[0-9A-Fa-f:.]+$/';

    private const USER_PATTERN = '/^[A-Za-z0-9._][A-Za-z0-9._-]{0,63}$/';

    /** The one alias the temporary known_hosts file holds its key under. */
    public const HOST_KEY_ALIAS = 'dbstudio-tunnel';

    /**
     * @return list<string>
     *
     * @throws InvalidArgumentException When a value could be read as an option.
     */
    public static function forTunnel(
        string $binary,
        SshTunnelConfig $ssh,
        string $knownHostsFile,
        string $emptyFile,
        ?string $keyFile,
        int $localPort,
        string $targetHost,
        int $targetPort,
        int $connectTimeout,
    ): array {
        if ($ssh->hostKey === null) {
            throw new InvalidArgumentException('An SSH tunnel needs the server\'s host key first.');
        }

        $host = self::host($ssh->connectHost());
        $target = self::host($targetHost);
        $user = preg_match(self::USER_PATTERN, $ssh->username) === 1 ? $ssh->username : throw new InvalidArgumentException('The SSH user name is not valid.');
        $key = $ssh->usesKey();

        if ($key && $keyFile === null) {
            throw new InvalidArgumentException('The private key file is missing.');
        }

        $options = [
            // Batch mode never prompts; a passphrase or password needs one prompt (askpass).
            'BatchMode' => $key && $ssh->passphrase() === null ? 'yes' : 'no',
            ...($key && $ssh->passphrase() === null ? [] : ['NumberOfPasswordPrompts' => '1']),
            'StrictHostKeyChecking' => 'yes',
            'UserKnownHostsFile' => $knownHostsFile,
            'GlobalKnownHostsFile' => $emptyFile,
            'HostKeyAlias' => self::HOST_KEY_ALIAS,
            'CheckHostIP' => 'no',
            'UpdateHostKeys' => 'no',
            'IdentitiesOnly' => 'yes',
            'IdentityFile' => $key ? (string) $keyFile : 'none',
            'IdentityAgent' => 'none',
            'PreferredAuthentications' => $key ? 'publickey' : 'password',
            'PubkeyAuthentication' => $key ? 'yes' : 'no',
            'PasswordAuthentication' => $key ? 'no' : 'yes',
            'KbdInteractiveAuthentication' => 'no',
            'GSSAPIAuthentication' => 'no',
            'HostbasedAuthentication' => 'no',
            'ExitOnForwardFailure' => 'yes',
            'ConnectTimeout' => (string) max(1, $connectTimeout),
            'ServerAliveInterval' => '15',
            'ServerAliveCountMax' => '2',
            'ControlMaster' => 'no',
            'ControlPath' => 'none',
            'PermitLocalCommand' => 'no',
            'ProxyCommand' => 'none',
            'ProxyJump' => 'none',
            'ForwardAgent' => 'no',
            'ForwardX11' => 'no',
            'Tunnel' => 'no',
            // "Authenticated to …" on stderr says the tunnel is up (no secret is logged).
            // DEBUG1: "Local forwarding listening on … port N." tells when the tunnel is ready.
            'LogLevel' => 'DEBUG1',
        ];

        $arguments = [$binary, '-N', '-T', '-F', $emptyFile];

        foreach ($options as $name => $value) {
            $arguments[] = '-o';
            $arguments[] = $name.'='.$value;
        }

        $forwardTarget = str_contains($target, ':') ? '['.$target.']' : $target;

        return [
            ...$arguments,
            '-L', sprintf('127.0.0.1:%d:%s:%d', $localPort, $forwardTarget, $targetPort),
            '-p', (string) $ssh->port,
            '-l', $user,
            '--', $host,
        ];
    }

    /**
     * Arguments that read a server's host key with ssh itself (ssh-keyscan on Windows
     * cannot talk to current servers): every way to log in is off, so nothing is sent
     * but the key exchange; ssh stores the key it was shown in $knownHostsFile, then the
     * login fails. Key types in the order ed25519, ECDSA, RSA.
     *
     * @return list<string>
     */
    public static function forHostKeyScan(string $binary, string $address, int $port, string $knownHostsFile, string $emptyFile, int $timeout): array
    {
        $options = [
            'BatchMode' => 'yes',
            'StrictHostKeyChecking' => 'accept-new',
            'UserKnownHostsFile' => $knownHostsFile,
            'GlobalKnownHostsFile' => $emptyFile,
            'HostKeyAlias' => self::HOST_KEY_ALIAS,
            'HostKeyAlgorithms' => 'ssh-ed25519,ecdsa-sha2-nistp256,ecdsa-sha2-nistp384,ecdsa-sha2-nistp521,rsa-sha2-512,rsa-sha2-256',
            'CheckHostIP' => 'no',
            'UpdateHostKeys' => 'no',
            'HashKnownHosts' => 'no',
            'IdentitiesOnly' => 'yes',
            'IdentityFile' => 'none',
            'IdentityAgent' => 'none',
            'PubkeyAuthentication' => 'no',
            'PasswordAuthentication' => 'no',
            'KbdInteractiveAuthentication' => 'no',
            'GSSAPIAuthentication' => 'no',
            'HostbasedAuthentication' => 'no',
            'ConnectTimeout' => (string) max(1, $timeout),
            'ControlMaster' => 'no',
            'ControlPath' => 'none',
            'PermitLocalCommand' => 'no',
            'ProxyCommand' => 'none',
            'ProxyJump' => 'none',
            'ForwardAgent' => 'no',
            'ForwardX11' => 'no',
        ];

        $arguments = [$binary, '-N', '-T', '-F', $emptyFile];

        foreach ($options as $name => $value) {
            $arguments[] = '-o';
            $arguments[] = $name.'='.$value;
        }

        return [...$arguments, '-p', (string) $port, '-l', 'dbstudio', '--', self::host($address)];
    }

    private static function host(string $value): string
    {
        $value = trim($value, '[]');

        if (str_starts_with($value, '-') || preg_match(self::HOST_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException('The host name is not valid.');
        }

        return $value;
    }
}
