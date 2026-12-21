<?php

declare(strict_types=1);

namespace Tests\Fixtures\Backup;

use App\Contracts\Backup\BackupStrategy;
use App\Data\Backup\BackupContext;
use App\Data\Backup\RestoreContext;
use App\Data\Backup\RestoreOutcome;
use App\Data\Database\Connection\ConnectionConfig;
use App\Enums\Backup\BackupTool;
use App\Exceptions\Backup\BackupFailedException;
use App\Services\Backup\BackupProgress;
use Closure;

/**
 * A backup strategy that writes N chunks of bytes, calling the progress check between
 * them, and records every call in order. Failures are set per call kind.
 */
final class FakeBackupStrategy implements BackupStrategy
{
    /** @var list<string> */
    public array $calls = [];

    /** @var list<BackupContext> */
    public array $backups = [];

    /** @var list<RestoreContext> */
    public array $restores = [];

    /** @var array<string, true> */
    public array $databases = [];

    /** @var list<string> */
    public array $warnings = [];

    public ?string $failBackup = null;

    public ?string $failRestore = null;

    /** @var (Closure(int): void)|null Runs before each chunk with its number (1-based). */
    public ?Closure $beforeChunk = null;

    public function __construct(
        public int $chunks = 3,
        public int $chunkBytes = 1000,
        public float $pause = 0.0,
    ) {}

    public function tool(): ?BackupTool
    {
        return null;
    }

    public function backup(BackupContext $context, string $partPath, BackupProgress $progress): void
    {
        $this->calls[] = 'backup:'.$context->database;
        $this->backups[] = $context;
        $progress->phase('dumping');
        if ($this->failBackup !== null) {
            throw new BackupFailedException('backup_failed', $this->failBackup);
        }

        $handle = fopen($partPath, 'wb');
        if ($handle === false) {
            throw new \RuntimeException('Could not write the fake backup.');
        }
        try {
            for ($chunk = 1; $chunk <= $this->chunks; $chunk++) {
                if ($this->beforeChunk !== null) {
                    ($this->beforeChunk)($chunk);
                }
                fwrite($handle, str_repeat('x', $this->chunkBytes));
                $progress->bytes($chunk * $this->chunkBytes);
                if ($this->pause > 0) {
                    usleep((int) ($this->pause * 1000000));
                }
                $progress->check();
            }
        } finally {
            fclose($handle);
        }
    }

    public function restore(RestoreContext $context, string $filePath, BackupProgress $progress): RestoreOutcome
    {
        $this->calls[] = 'restore:'.$context->database;
        $this->restores[] = $context;
        $progress->phase('restoring');
        $progress->check();
        if ($this->failRestore !== null) {
            throw new BackupFailedException('restore_failed', $this->failRestore);
        }

        return new RestoreOutcome($this->warnings);
    }

    public function createDatabase(ConnectionConfig $config, string $name): void
    {
        $this->calls[] = 'createDatabase:'.$name;
        if (isset($this->databases[$name])) {
            throw new BackupFailedException('database_exists', sprintf('Database %s already exists.', $name));
        }
        $this->databases[$name] = true;
    }

    public function databaseExists(ConnectionConfig $config, string $name): bool
    {
        return isset($this->databases[$name]);
    }

    public function emptyTables(ConnectionConfig $config, string $database, array $tables): void
    {
        $this->calls[] = 'emptyTables:'.$database.':'.implode(',', array_map(static fn ($table): string => $table->name, $tables));
    }
}
