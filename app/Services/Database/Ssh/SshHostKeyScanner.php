<?php

declare(strict_types=1);

namespace App\Services\Database\Ssh;

use App\Data\Database\Connection\ScannedHostKey;
use App\Exceptions\Database\SshTunnelException;
use InvalidArgumentException;
use Symfony\Component\Process\Process;

/**
 * Reads the host key an SSH server presents, for the user to confirm (spec §2).
 *
 * Runs ssh with every login method off and StrictHostKeyChecking=accept-new into an
 * empty temporary known_hosts: the key exchange happens, ssh records the key, and the
 * login fails without anything being sent. The address must be the one
 * ConnectionPolicy authorised, so the key belongs to the server the tunnel will reach.
 */
class SshHostKeyScanner
{
    public function __construct(
        private readonly string $binary,
        private readonly string $runtimeDirectory,
    ) {}

    /**
     * @throws SshTunnelException When the server cannot be reached or shows no key.
     */
    public function scan(string $address, int $port, int $timeout, string $hostForMessages): ScannedHostKey
    {
        if (! SshTunnelFactory::usableBinary($this->binary)) {
            throw new SshTunnelException('ssh_failed', 'SSH tunnels are unavailable: the SSH client was not found on the server.');
        }

        $workspace = SshWorkspace::create($this->runtimeDirectory);

        try {
            $known = $workspace->write('known_hosts', '');
            $empty = $workspace->write('empty', '');

            $process = new Process(SshCommand::forHostKeyScan($this->binary, $address, $port, $known, $empty, $timeout), null, SshEnvironment::current(), null, $timeout + 5);
            $process->run();

            foreach (preg_split('/\R/', (string) @file_get_contents($known)) ?: [] as $line) {
                $parts = preg_split('/\s+/', trim($line)) ?: [];

                if (count($parts) >= 3 && $parts[0] === SshCommand::HOST_KEY_ALIAS) {
                    try {
                        return ScannedHostKey::fromLine($parts[1].' '.$parts[2]);
                    } catch (InvalidArgumentException) {
                        break;
                    }
                }
            }

            $code = SshErrorClassifier::classify($process->getErrorOutput());

            throw SshErrorClassifier::exception($code === 'ssh_auth_failed' ? 'ssh_failed' : $code, $hostForMessages);
        } finally {
            $workspace->remove();
        }
    }
}
