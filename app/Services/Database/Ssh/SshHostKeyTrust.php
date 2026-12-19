<?php

declare(strict_types=1);

namespace App\Services\Database\Ssh;

use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\ScannedHostKey;
use App\Exceptions\Database\DatabaseDriverException;
use App\Services\Database\ConnectionPolicy;
use Illuminate\Validation\ValidationException;

/**
 * Reads and confirms SSH host keys for the dialog's trust step (spec §2). The scan
 * goes to the address the network policy authorised for the SSH host, so it reads the
 * key of the server the tunnel will reach.
 */
class SshHostKeyTrust
{
    public function __construct(
        private readonly ConnectionPolicy $policy,
        private readonly SshHostKeyScanner $scanner,
    ) {}

    /**
     * @throws DatabaseDriverException When the policy refuses the SSH host or it cannot be reached.
     */
    public function scan(ConnectionConfig $config): ScannedHostKey
    {
        if ($config->ssh === null) {
            throw new \LogicException('The connection has no SSH tunnel.');
        }

        [$ssh] = $this->policy->authorizeSsh($config->ssh, $config);

        return $this->scanner->scan($ssh->connectHost(), $ssh->port, max(3, min($config->connectTimeoutSeconds, 20)), $ssh->host);
    }

    /**
     * The key the server shows now, when its fingerprint is the one the user confirmed.
     *
     * @throws ValidationException When the server now shows another key.
     * @throws DatabaseDriverException
     */
    public function confirm(ConnectionConfig $config, string $fingerprint): ScannedHostKey
    {
        $key = $this->scan($config);

        if (! hash_equals($key->fingerprint, $fingerprint)) {
            throw ValidationException::withMessages(['ssh.trusted_fingerprint' => 'The server now shows another key.']);
        }

        return $key;
    }
}
