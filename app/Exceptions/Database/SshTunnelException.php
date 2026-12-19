<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

use Throwable;

/**
 * The SSH tunnel in front of a connection could not be opened or broke. The message names
 * the SSH host and never holds anything ssh printed (it is mapped to a code first).
 */
final class SshTunnelException extends ConnectionFailedException
{
    /** The codes a user can see; see SshErrorClassifier. */
    public const CODES = ['ssh_auth_failed', 'ssh_host_key_unverified', 'ssh_host_key_changed', 'ssh_unreachable', 'ssh_forward_failed', 'ssh_failed'];

    public function __construct(private readonly string $sshCode, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function errorCode(): string
    {
        return in_array($this->sshCode, self::CODES, true) ? $this->sshCode : 'ssh_failed';
    }
}
