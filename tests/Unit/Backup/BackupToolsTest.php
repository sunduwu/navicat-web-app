<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Enums\Backup\BackupTool;
use App\Enums\DatabaseType;
use App\Services\Backup\BackupTools;
use PHPUnit\Framework\TestCase;

class BackupToolsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dbstudio_it_tools_'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    private function fakeTool(string $name): string
    {
        $path = $this->dir.DIRECTORY_SEPARATOR.$name.(PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
        file_put_contents($path, '');

        return $path;
    }

    /**
     * @param  array<string, string|null>  $paths
     */
    private function tools(array $paths, string $version = 'pg_dump (PostgreSQL) 17.2'): BackupTools
    {
        return new BackupTools($paths, static fn (string $path): string => $version);
    }

    public function test_a_tool_must_be_an_absolute_path_with_the_expected_name(): void
    {
        $bash = $this->fakeTool('bash');
        $pgDump = $this->fakeTool('pg_dump');

        $this->assertNull($this->tools(['pg_dump' => 'pg_dump'])->path(BackupTool::PgDump));
        $this->assertNull($this->tools(['pg_dump' => $bash])->path(BackupTool::PgDump));
        $this->assertNull($this->tools(['pg_dump' => $this->dir.DIRECTORY_SEPARATOR.'missing'.DIRECTORY_SEPARATOR.'pg_dump'])->path(BackupTool::PgDump));
        $this->assertNull($this->tools([])->path(BackupTool::PgDump));
        $this->assertSame($pgDump, $this->tools(['pg_dump' => $pgDump])->path(BackupTool::PgDump));
    }

    public function test_missing_tool_reason(): void
    {
        $availability = $this->tools([])->availability(DatabaseType::PostgreSQL);

        $this->assertFalse($availability->available);
        $this->assertSame('pg_dump is not configured', $availability->reason);
        $this->assertSame([
            ['tool' => 'pg_dump', 'found' => false, 'version' => null],
            ['tool' => 'pg_restore', 'found' => false, 'version' => null],
        ], $availability->tools);
    }

    public function test_pg_dump_older_than_the_server_is_refused(): void
    {
        $tools = $this->tools(['pg_dump' => $this->fakeTool('pg_dump'), 'pg_restore' => $this->fakeTool('pg_restore')], 'pg_dump (PostgreSQL) 15.4');

        $this->assertTrue($tools->availability(DatabaseType::PostgreSQL)->available);
        $this->assertTrue($tools->availability(DatabaseType::PostgreSQL, '15.1')->available);

        $refused = $tools->availability(DatabaseType::PostgreSQL, '17.2');
        $this->assertFalse($refused->available);
        $this->assertSame('pg_dump 15 cannot dump a PostgreSQL 17 server', $refused->reason);
        $this->assertSame('15.4', $refused->tools[0]['version']);
    }

    public function test_mysql_versions_are_not_compared(): void
    {
        $tools = $this->tools(['mysqldump' => $this->fakeTool('mysqldump'), 'mysql' => $this->fakeTool('mysql')], 'mysqldump  Ver 10.13 Distrib 10.4.32-MariaDB');

        $this->assertTrue($tools->availability(DatabaseType::MariaDB, '11.4.2-MariaDB')->available);
        // MariaDB's clients name the release they belong to after "Distrib"; that is the version shown.
        $this->assertSame('10.4.32', $tools->version(BackupTool::MySqlDump));
        $this->assertSame('8.0.36', $this->tools(['mysqldump' => $this->fakeTool('mysqldump')], 'mysqldump  Ver 8.0.36 for Linux on x86_64')->version(BackupTool::MySqlDump));
        $this->assertSame('mysql is not configured', $this->tools(['mysqldump' => $this->fakeTool('mysqldump')])->availability(DatabaseType::MySQL)->reason);
    }

    public function test_sqlite_and_cockroachdb_need_no_tool(): void
    {
        foreach ([DatabaseType::SQLite, DatabaseType::CockroachDB] as $type) {
            $availability = $this->tools([])->availability($type);
            $this->assertTrue($availability->available, $type->value);
            $this->assertNull($availability->reason);
            $this->assertSame([], $availability->tools);
        }
    }

    public function test_sql_server_and_oracle_are_unavailable_with_their_reason(): void
    {
        $this->assertSame(
            'SQL Server backups are written by the server itself and are not available in DB Studio.',
            $this->tools([])->availability(DatabaseType::SQLServer)->reason,
        );
        $this->assertSame(
            'Oracle backups need Data Pump on the server and are not available in DB Studio.',
            $this->tools([])->availability(DatabaseType::Oracle)->reason,
        );
        $this->assertFalse(DatabaseType::Oracle->supportsBackup());
        $this->assertSame([BackupTool::PgDump, BackupTool::PgRestore], DatabaseType::PostgreSQL->backupTools());
    }
}
