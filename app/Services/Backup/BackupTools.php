<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Data\Backup\BackupAvailability;
use App\Enums\Backup\BackupTool;
use App\Enums\DatabaseType;
use Closure;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The configured engine tools (Phase 9B): where they are, which version, and whether a
 * backup of an engine can be made with them.
 */
final class BackupTools
{
    /** @var array<string, string|null> */
    private array $versions = [];

    /** @var array<string, string|null> */
    private array $outputs = [];

    /**
     * @param  array<string, string|null>  $paths  Tool value => configured path.
     * @param  (Closure(string): (string|null))|null  $readVersion  Reads "--version" of a tool path.
     */
    public function __construct(
        private readonly array $paths,
        private readonly ?Closure $readVersion = null,
    ) {}

    /**
     * The tool's path when it is absolute, names the tool itself and exists.
     */
    public function path(BackupTool $tool): ?string
    {
        $path = $this->paths[$tool->value] ?? null;
        if (! is_string($path) || $path === '' || ! self::isAbsolute($path)) {
            return null;
        }

        if (! in_array(strtolower(basename(str_replace('\\', '/', $path))), $tool->fileNames(), true) || ! is_file($path)) {
            return null;
        }

        return $path;
    }

    /**
     * The tool's version number (e.g. "17.2"), or null when it is missing or cannot be run.
     */
    public function version(BackupTool $tool): ?string
    {
        if (array_key_exists($tool->value, $this->versions)) {
            return $this->versions[$tool->value];
        }

        $output = $this->output($tool);
        // MariaDB's clients report their own number, then the release after "Distrib".
        $version = $output !== null && (preg_match('/Distrib\s+(\d+(?:\.\d+)+)/', $output, $match) === 1 || preg_match('/(\d+(?:\.\d+)+)/', $output, $match) === 1) ? $match[1] : null;

        return $this->versions[$tool->value] = $version;
    }

    /**
     * Whether the tool is MariaDB's client (its TLS options differ from MySQL's).
     */
    public function isMariaDbClient(BackupTool $tool): bool
    {
        return str_contains(strtolower((string) $this->output($tool)), 'mariadb');
    }

    private function output(BackupTool $tool): ?string
    {
        if (array_key_exists($tool->value, $this->outputs)) {
            return $this->outputs[$tool->value];
        }

        $path = $this->path($tool);

        return $this->outputs[$tool->value] = $path === null ? null : ($this->readVersion ?? self::runVersion(...))($path);
    }

    public function availability(DatabaseType $type, ?string $serverVersion = null): BackupAvailability
    {
        if (! $type->supportsBackup()) {
            return new BackupAvailability(false, $type->backupUnavailableReason(), []);
        }

        $tools = [];
        $reason = null;
        foreach ($type->backupTools() as $tool) {
            $found = $this->path($tool) !== null;
            $version = $found ? $this->version($tool) : null;
            $tools[] = ['tool' => $tool->value, 'found' => $found, 'version' => $version];
            $reason ??= $found ? null : $tool->value.' is not configured';
        }

        $reason ??= $this->versionProblem($type, $serverVersion);

        return new BackupAvailability($reason === null, $reason, $tools);
    }

    /**
     * pg_dump refuses a server of a newer major version.
     */
    private function versionProblem(DatabaseType $type, ?string $serverVersion): ?string
    {
        if ($type !== DatabaseType::PostgreSQL || $serverVersion === null) {
            return null;
        }

        $tool = self::major($this->version(BackupTool::PgDump));
        $server = self::major($serverVersion);

        return $tool !== null && $server !== null && $tool < $server
            ? sprintf('pg_dump %d cannot dump a PostgreSQL %d server', $tool, $server)
            : null;
    }

    private static function major(?string $version): ?int
    {
        return $version !== null && preg_match('/(\d+)/', $version, $match) === 1 ? (int) $match[1] : null;
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1;
    }

    /**
     * Runs "<tool> --version" (5 s at most).
     */
    public static function runVersion(string $path): ?string
    {
        try {
            $process = new Process([$path, '--version']);
            $process->setTimeout(5);
            $process->run();

            return $process->isSuccessful() ? $process->getOutput() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
