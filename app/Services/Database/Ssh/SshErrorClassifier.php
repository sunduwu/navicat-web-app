<?php

declare(strict_types=1);

namespace App\Services\Database\Ssh;

use App\Exceptions\Database\SshTunnelException;

/**
 * Turns what ssh printed into an error code and a message of our own. ssh's own text is
 * never shown: it can name files and users of the server running this application.
 */
final class SshErrorClassifier
{
    /** Internal: the local port was taken between choosing it and ssh binding it. */
    public const PORT_TAKEN = 'ssh_port_taken';

    public static function classify(string $stderr): string
    {
        $text = strtolower($stderr);

        return match (true) {
            str_contains($text, 'remote host identification has changed'),
            str_contains($text, 'host key verification failed'),
            str_contains($text, 'host key for') && str_contains($text, 'has changed') => 'ssh_host_key_changed',
            str_contains($text, 'permission denied'),
            str_contains($text, 'too many authentication failures') => 'ssh_auth_failed',
            str_contains($text, 'open failed'),
            str_contains($text, 'administratively prohibited') => 'ssh_forward_failed',
            str_contains($text, 'address already in use'),
            str_contains($text, 'cannot listen to port') => self::PORT_TAKEN,
            str_contains($text, 'connection refused'),
            str_contains($text, 'timed out'),
            str_contains($text, 'could not resolve'),
            str_contains($text, 'no route to host'),
            str_contains($text, 'network is unreachable') => 'ssh_unreachable',
            default => 'ssh_failed',
        };
    }

    public static function message(string $code, string $host): string
    {
        return match ($code) {
            'ssh_auth_failed' => sprintf('The SSH server %s refused the user name, password or key.', $host),
            'ssh_host_key_unverified' => sprintf('The host key of the SSH server %s has not been verified yet. Test the connection to see it.', $host),
            'ssh_host_key_changed' => "The SSH server's host key changed. If you expected this, forget the stored key and test again.",
            'ssh_unreachable' => sprintf('The SSH server %s could not be reached.', $host),
            'ssh_forward_failed' => sprintf('The SSH server %s could not reach the database: check the database host and port, and that the server allows forwarding.', $host),
            default => sprintf('The SSH tunnel through %s could not be opened.', $host),
        };
    }

    public static function exception(string $code, string $host): SshTunnelException
    {
        return new SshTunnelException($code, self::message($code, $host));
    }
}
