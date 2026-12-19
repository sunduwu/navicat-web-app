<?php

declare(strict_types=1);

namespace App\Services\Database\Ssh;

use App\Data\Database\Connection\SshTunnelConfig;
use App\Exceptions\Database\SshTunnelException;
use SensitiveParameter;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Starts SSH tunnels with the OpenSSH client (spec §4).
 *
 * The private key, the known_hosts file holding the pinned key and the askpass marker
 * live in a private folder created for one start and deleted as soon as ssh has
 * authenticated or failed. A password or passphrase reaches ssh only through the
 * askpass helper's environment. Every tunnel leaves a pid file so prune() can stop one
 * that outlived a crashed request.
 */
class SshTunnelFactory
{
    private const ATTEMPTS = 3;

    /** Seconds after "Authenticated to" before a start counts as ready without ssh's listener line. */
    private const LISTENER_GRACE = 5;

    /**
     * Tunnels and key folders of this process, stopped and removed by a shutdown function:
     * after a fatal error or a request timeout no destructor runs, but shutdown functions do.
     *
     * @var array<int, \WeakReference<SshTunnel>>
     */
    private static array $live = [];

    /** @var array<int, SshWorkspace> */
    private static array $starting = [];

    private static bool $shutdownRegistered = false;

    /**
     * @param  string  $binary  Absolute path of ssh / ssh.exe (config database-connections.ssh.binary).
     * @param  string  $runtimeDirectory  Private folder for key files and pid files.
     * @param  string  $askpassDirectory  Folder holding askpass.php and its wrappers.
     * @param  string  $phpBinary  The PHP CLI that runs askpass.php.
     */
    public function __construct(
        private readonly string $binary,
        private readonly string $runtimeDirectory,
        private readonly string $askpassDirectory,
        private readonly string $phpBinary,
        private readonly int $startTimeoutSeconds = 15,
    ) {}

    /**
     * Whether the configured client can be used: an absolute path to an existing file
     * named ssh (or ssh.exe).
     */
    /** ssh has its local listener up (LogLevel DEBUG1 reports it). */
    public static function listenerReady(string $stderr, int $port): bool
    {
        return preg_match('/Local forwarding listening on \S+ port '.$port.'\.(?:\R|$)/', $stderr) === 1;
    }

    /** Stops what this process started and did not stop itself (shutdown function). */
    public static function stopAll(): void
    {
        foreach (self::$live as $reference) {
            $reference->get()?->stop();
        }

        foreach (self::$starting as $workspace) {
            $workspace->remove();
        }

        self::$live = self::$starting = [];
    }

    private static function track(SshTunnel $tunnel): void
    {
        if (! self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'stopAll']);
        }

        foreach (self::$live as $id => $reference) {
            if ($reference->get() === null) {
                unset(self::$live[$id]);
            }
        }

        self::$live[spl_object_id($tunnel)] = \WeakReference::create($tunnel);
    }

    public static function usableBinary(string $path, string $name = 'ssh'): bool
    {
        $absolute = str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
        $base = strtolower(basename(str_replace('\\', '/', $path)));

        return $absolute && in_array($base, [$name, $name.'.exe'], true) && is_file($path);
    }

    /**
     * @throws SshTunnelException
     */
    public function open(SshTunnelConfig $ssh, string $targetHost, int $targetPort, int $connectTimeout): SshTunnel
    {
        if (! self::usableBinary($this->binary)) {
            throw new SshTunnelException('ssh_failed', 'SSH tunnels are unavailable: the SSH client was not found on the server.');
        }

        if ($ssh->hostKey === null) {
            throw SshErrorClassifier::exception('ssh_host_key_unverified', $ssh->host);
        }

        $last = null;

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            try {
                return $this->start($ssh, $targetHost, $targetPort, $connectTimeout);
            } catch (PortTakenException $exception) {
                $last = $exception;
            }
        }

        throw SshErrorClassifier::exception('ssh_failed', $ssh->host);
    }

    /**
     * Stop tunnels whose request died without stopping them, and delete their files.
     */
    public function prune(int $olderThanSeconds): int
    {
        $stopped = 0;

        foreach (glob($this->runtimeDirectory.DIRECTORY_SEPARATOR.'*.pid') ?: [] as $file) {
            $modified = @filemtime($file);

            if ($modified === false || $modified >= time() - $olderThanSeconds) {
                continue;
            }

            $record = json_decode((string) @file_get_contents($file), true);
            $pid = is_array($record) && is_int($record['pid'] ?? null) ? $record['pid'] : null;

            if ($pid !== null && $this->isOurSsh($pid, is_string($record['hash'] ?? null) ? $record['hash'] : '', is_string($record['marker'] ?? null) ? $record['marker'] : '')) {
                $this->kill($pid);
                $stopped++;
            }

            @unlink($file);
        }

        foreach (glob($this->runtimeDirectory.DIRECTORY_SEPARATOR.'start-*', GLOB_ONLYDIR) ?: [] as $directory) {
            $modified = @filemtime($directory);

            if ($modified !== false && $modified < time() - $olderThanSeconds) {
                SshWorkspace::removeDirectory($directory);
            }
        }

        return $stopped;
    }

    /**
     * @throws SshTunnelException
     * @throws PortTakenException When the chosen port was taken before ssh could bind it.
     */
    private function start(SshTunnelConfig $ssh, string $targetHost, int $targetPort, int $connectTimeout): SshTunnel
    {
        $workspace = SshWorkspace::create($this->runtimeDirectory);
        self::$starting[spl_object_id($workspace)] = $workspace;

        if (! self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'stopAll']);
        }

        try {
            $known = $workspace->write('known_hosts', SshCommand::HOST_KEY_ALIAS.' '.trim((string) $ssh->hostKey)."\n");
            $empty = $workspace->write('empty', '');
            $key = $ssh->usesKey() ? $workspace->write('key', (string) $ssh->privateKey()) : null;
            $port = $this->freePort();
            $command = SshCommand::forTunnel($this->binary, $ssh, $known, $empty, $key, $port, $targetHost, $targetPort, $connectTimeout);

            $process = new Process($command, null, $this->environment($ssh, $workspace), null, null);
            $process->start();
            // The child has its environment: keep no secret in this object (traces, dumps).
            $process->setEnv([]);

            $pidFile = $this->writePidFile($process, $command, basename(dirname($known)));
            $tunnel = new SshTunnel($process, $port, $ssh->host, $pidFile);
            self::track($tunnel);

            try {
                $this->waitUntilReady($process, $port, $ssh->host, $connectTimeout);
            } catch (Throwable $exception) {
                $tunnel->stop();

                throw $exception;
            }

            return $tunnel;
        } finally {
            // The key and the pinned key are read during the handshake only.
            $workspace->remove();
            unset(self::$starting[spl_object_id($workspace)]);
        }
    }

    /**
     * @throws SshTunnelException
     * @throws PortTakenException
     */
    private function waitUntilReady(#[SensitiveParameter] Process $process, int $port, string $host, int $connectTimeout): void
    {
        $deadline = microtime(true) + max($this->startTimeoutSeconds, $connectTimeout + 2);
        $authenticated = null;

        while (microtime(true) < $deadline) {
            if (! $process->isRunning()) {
                $code = SshErrorClassifier::classify($process->getErrorOutput());

                if ($code === SshErrorClassifier::PORT_TAKEN) {
                    throw new PortTakenException;
                }

                throw SshErrorClassifier::exception($code, $host);
            }

            if ($authenticated === null && str_contains($process->getErrorOutput(), 'Authenticated to')) {
                $authenticated = microtime(true);
            }

            // Ready once ssh reports its listener (never probed by binding the port, which
            // would race ssh for it; never by connecting, which would reach the database).
            if (self::listenerReady($process->getErrorOutput(), $port)
                || ($authenticated !== null && microtime(true) - $authenticated > self::LISTENER_GRACE)) {
                return;
            }

            usleep(30_000);
        }

        throw SshErrorClassifier::exception(SshErrorClassifier::classify($process->getErrorOutput()) === 'ssh_failed' ? 'ssh_unreachable' : SshErrorClassifier::classify($process->getErrorOutput()), $host);
    }

    /**
     * @return array<string, string|false>
     */
    private function environment(#[SensitiveParameter] SshTunnelConfig $ssh, SshWorkspace $workspace): array
    {
        $secret = $ssh->usesKey() ? $ssh->passphrase() : $ssh->password();
        $windows = PHP_OS_FAMILY === 'Windows';
        $askpass = $this->askpassDirectory.DIRECTORY_SEPARATOR.($windows ? 'askpass.cmd' : 'askpass');

        // ssh runs SSH_ASKPASS directly: a copy that lost its mode (zip, core.fileMode=false)
        // would fail every password login.
        if (! $windows && is_file($askpass) && ! is_executable($askpass)) {
            @chmod($askpass, 0755);
        }

        return SshEnvironment::current([
            'SSH_ASKPASS' => $askpass,
            'SSH_ASKPASS_REQUIRE' => 'force',
            'DISPLAY' => 'none',
            'DBSTUDIO_PHP' => $this->phpBinary,
            'DBSTUDIO_SSH_SECRET' => $secret ?? '',
            'DBSTUDIO_SSH_ASKED' => $workspace->file('asked'),
        ]);
    }

    private function freePort(): int
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);

        if ($server === false) {
            throw new SshTunnelException('ssh_failed', 'No local port is free for an SSH tunnel.');
        }

        $name = (string) stream_socket_get_name($server, false);
        fclose($server);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /**
     * @param  list<string>  $command
     */
    private function writePidFile(Process $process, array $command, string $marker): string
    {
        $path = $this->runtimeDirectory.DIRECTORY_SEPARATOR.bin2hex(random_bytes(12)).'.pid';
        @file_put_contents($path, (string) json_encode([
            'pid' => $process->getPid(),
            'started' => time(),
            'hash' => hash('sha256', implode("\0", $command)),
            // The start folder's random name: part of this command line only.
            'marker' => $marker,
        ]), LOCK_EX);

        return $path;
    }

    /**
     * Only an ssh process started by us is stopped: on Linux its command line must still
     * match the one recorded. On Windows the recorded pid is the cmd.exe that Symfony
     * Process wraps every command in: its command line must still name our ssh options
     * and the start folder's random name.
     */
    private function isOurSsh(int $pid, string $hash, string $marker): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            if (preg_match('/^start-[0-9a-f]{24}$/', $marker) !== 1) {
                return false;
            }

            $query = new Process(['powershell', '-NoProfile', '-NonInteractive', '-Command',
                '(Get-CimInstance Win32_Process -Filter "ProcessId = '.$pid.'").CommandLine'], null, SshEnvironment::current());
            $query->run();
            $commandLine = $query->getOutput();

            return str_contains($commandLine, 'HostKeyAlias='.SshCommand::HOST_KEY_ALIAS) && str_contains($commandLine, $marker);
        }

        $commandLine = @file_get_contents('/proc/'.$pid.'/cmdline');

        return is_string($commandLine) && hash_equals($hash, hash('sha256', rtrim($commandLine, "\0")));
    }

    private function kill(int $pid): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            // /T: the ssh.exe under the cmd.exe wrapper goes too.
            (new Process(['taskkill', '/F', '/T', '/PID', (string) $pid], null, SshEnvironment::current()))->run();
        } elseif (function_exists('posix_kill')) {
            posix_kill($pid, 15);
        }
    }
}
