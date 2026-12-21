<?php

declare(strict_types=1);

namespace App\Services\Backup\Process;

use App\Services\Database\Ssh\SshWorkspace;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

/**
 * A private folder for the files one tool run needs: the MySQL option file, the
 * PostgreSQL password file, TLS certificates and keys. Readable by this account only
 * (0700/0600, and the ACL on Windows), and deleted when the run ends, when it fails,
 * and at the latest when PHP shuts down.
 */
final class ToolWorkspace
{
    private bool $destroyed = false;

    private function __construct(public readonly string $path)
    {
        register_shutdown_function(function (): void {
            $this->destroy();
        });
    }

    public static function create(?string $root = null): self
    {
        $root ??= storage_path('app/backups/.work');
        if (! is_dir($root) && ! @mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new RuntimeException('The work folder for backups cannot be created.');
        }

        $path = $root.DIRECTORY_SEPARATOR.'run-'.bin2hex(random_bytes(12));
        if (! @mkdir($path, 0700)) {
            throw new RuntimeException('The work folder for backups cannot be created.');
        }
        SshWorkspace::restrictToOwner($path);

        return new self($path);
    }

    /**
     * Removes work folders older than $seconds: those of a worker that was killed before
     * it could clean up (they may hold a password file). Returns how many went.
     */
    public static function prune(?string $root = null, int $seconds = 86400): int
    {
        $root ??= storage_path('app/backups/.work');
        $removed = 0;
        foreach (glob($root.DIRECTORY_SEPARATOR.'run-*', GLOB_ONLYDIR) ?: [] as $folder) {
            $modified = @filemtime($folder);
            if ($modified !== false && $modified < time() - $seconds) {
                (new self($folder))->destroy();
                $removed += is_dir($folder) ? 0 : 1;
            }
        }

        return $removed;
    }

    /**
     * Writes one private file and returns its path.
     */
    public function file(string $name, #[SensitiveParameter] string $contents): string
    {
        if (preg_match('/^[a-z0-9_][a-z0-9_.-]*$/', $name) !== 1) {
            throw new InvalidArgumentException('Invalid work file name.');
        }
        if ($this->destroyed) {
            throw new RuntimeException('The work folder is gone.');
        }

        $path = $this->path.DIRECTORY_SEPARATOR.$name;
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            throw new RuntimeException('A work file for the backup cannot be written.');
        }

        try {
            @chmod($path, 0600);
            if (fwrite($handle, $contents) !== strlen($contents)) {
                throw new RuntimeException('A work file for the backup cannot be written.');
            }
        } finally {
            fclose($handle);
        }
        SshWorkspace::restrictToOwner($path);

        return $path;
    }

    /**
     * Runs the callback and destroys the folder afterwards, whatever happens.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function guard(Closure $callback): mixed
    {
        try {
            return $callback();
        } finally {
            $this->destroy();
        }
    }

    public function destroy(): void
    {
        if ($this->destroyed) {
            return;
        }
        $this->destroyed = true;
        SshWorkspace::removeDirectory($this->path);
    }
}
