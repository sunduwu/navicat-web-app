<?php

declare(strict_types=1);

namespace App\Services\Database\Ssh;

use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Process\Process;

/**
 * A private folder for the files one ssh start needs (private key, known_hosts holding
 * the pinned key, the askpass marker). Readable by this account only, and deleted as
 * soon as ssh has read them.
 */
final class SshWorkspace
{
    private function __construct(public readonly string $path) {}

    public static function create(string $runtimeDirectory): self
    {
        if (! is_dir($runtimeDirectory) && ! @mkdir($runtimeDirectory, 0700, true) && ! is_dir($runtimeDirectory)) {
            throw new RuntimeException('The folder for SSH tunnels cannot be created.');
        }

        $path = $runtimeDirectory.DIRECTORY_SEPARATOR.'start-'.bin2hex(random_bytes(12));

        if (! @mkdir($path, 0700)) {
            throw new RuntimeException('The folder for SSH tunnels cannot be created.');
        }

        self::restrictToOwner($path);

        return new self($path);
    }

    public function file(string $name): string
    {
        return $this->path.DIRECTORY_SEPARATOR.$name;
    }

    public function write(string $name, #[SensitiveParameter] string $content): string
    {
        $path = $this->file($name);
        $handle = @fopen($path, 'xb');

        if ($handle === false) {
            throw new RuntimeException('A file for the SSH tunnel cannot be written.');
        }

        try {
            @chmod($path, 0600);

            if (fwrite($handle, $content) !== strlen($content)) {
                throw new RuntimeException('A file for the SSH tunnel cannot be written.');
            }
        } finally {
            fclose($handle);
        }

        self::restrictToOwner($path);

        return $path;
    }

    public function remove(): void
    {
        self::removeDirectory($this->path);
    }

    public static function removeDirectory(string $directory): void
    {
        foreach (glob($directory.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($directory);
    }

    /**
     * Windows OpenSSH refuses a key that other accounts can read, and file modes do not
     * apply there: the ACL is reduced to the account running this application.
     */
    private static function restrictToOwner(string $path): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return;
        }

        $user = getenv('USERNAME');
        $domain = getenv('USERDOMAIN');

        if (! is_string($user) || $user === '') {
            return;
        }

        $account = is_string($domain) && $domain !== '' ? $domain.'\\'.$user : $user;
        (new Process(['icacls', $path, '/inheritance:r', '/grant:r', $account.(is_dir($path) ? ':(OI)(CI)F' : ':F'), '/q']))->run();
    }
}
