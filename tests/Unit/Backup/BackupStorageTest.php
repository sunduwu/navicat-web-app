<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Data\Backup\BackupLimits;
use App\Enums\Backup\BackupContent;
use App\Enums\DatabaseType;
use App\Exceptions\Backup\BackupFailedException;
use App\Models\DatabaseBackup;
use App\Services\Backup\BackupStorage;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Tests\TestCase;

class BackupStorageTest extends TestCase
{
    private string $root;

    private int $free = PHP_INT_MAX;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/dbstudio_it_backups_'.Str::random(6));
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->root);
        parent::tearDown();
    }

    private function storage(int $minFree = 100, int $maxTotal = 1000): BackupStorage
    {
        return new BackupStorage(new BackupLimits(minFreeBytes: $minFree, maxTotalBytes: $maxTotal), new Filesystem, $this->root, fn (): int => $this->free);
    }

    private function backup(): DatabaseBackup
    {
        $backup = new DatabaseBackup;
        $backup->forceFill(['id' => (string) Str::uuid(), 'engine' => 'mysql']);

        return $backup;
    }

    public function test_begin_commit_records_size_and_checksum(): void
    {
        $storage = $this->storage();
        $backup = $this->backup();

        $part = $storage->begin($backup, 'sql.gz');
        $this->assertSame($backup->id.'.sql.gz', $backup->file_path);
        $this->assertStringEndsWith('.part', $part);
        file_put_contents($part, 'hello backup');

        $storage->commit($backup);

        $this->assertFileExists($storage->path($backup));
        $this->assertFileDoesNotExist($part);
        $this->assertSame(12, $backup->bytes);
        $this->assertSame(hash('sha256', 'hello backup'), $backup->checksum);
        $this->assertTrue($storage->verify($backup));
        $this->assertSame(12, $storage->totalBytes());
    }

    public function test_verify_detects_a_changed_or_missing_file(): void
    {
        $storage = $this->storage();
        $backup = $this->backup();
        file_put_contents($storage->begin($backup, 'dump'), 'abc');
        $storage->commit($backup);

        file_put_contents($storage->path($backup), 'abd');
        $this->assertFalse($storage->verify($backup));

        unlink($storage->path($backup));
        $this->assertFalse($storage->verify($backup));
    }

    public function test_assert_room_refuses_below_min_free_or_over_total(): void
    {
        $storage = $this->storage(minFree: 100, maxTotal: 1000);
        $storage->assertRoom(500);

        $this->free = 99;
        try {
            $storage->assertRoom();
            $this->fail('Expected disk_full.');
        } catch (BackupFailedException $exception) {
            $this->assertSame('disk_full', $exception->errorCode());
            $this->assertSame('The server does not have enough free disk space for this backup.', $exception->getMessage());
        }

        $this->free = PHP_INT_MAX;
        $this->expectException(BackupFailedException::class);
        $storage->assertRoom(1001);
    }

    public function test_discard_removes_part_and_file(): void
    {
        $storage = $this->storage();
        $backup = $this->backup();
        file_put_contents($storage->begin($backup, 'sql.gz'), 'x');
        $storage->discard($backup);
        $this->assertFileDoesNotExist($storage->path($backup).'.part');

        file_put_contents($storage->begin($backup, 'sql.gz'), 'x');
        $storage->commit($backup);
        $storage->discard($backup);
        $this->assertFileDoesNotExist($storage->path($backup));
    }

    public function test_extension_per_engine_and_content(): void
    {
        $this->assertSame('sql.gz', BackupStorage::extension(DatabaseType::MariaDB, BackupContent::Both, true));
        $this->assertSame('dump', BackupStorage::extension(DatabaseType::PostgreSQL, BackupContent::Data, false));
        $this->assertSame('sqlite.gz', BackupStorage::extension(DatabaseType::SQLite, BackupContent::Both, true));
        $this->assertSame('sql.gz', BackupStorage::extension(DatabaseType::SQLite, BackupContent::Structure, true));
        $this->assertSame('sql.gz', BackupStorage::extension(DatabaseType::CockroachDB, BackupContent::Both, true));
    }
}
