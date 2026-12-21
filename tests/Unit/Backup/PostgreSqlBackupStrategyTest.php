<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Contracts\System\ExtensionInspector;
use App\Data\Backup\BackupContext;
use App\Data\Backup\RestoreContext;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\SslConfig;
use App\Data\Database\Metadata\TableReference;
use App\Enums\Backup\BackupContent;
use App\Enums\DatabaseType;
use App\Enums\SslMode;
use App\Exceptions\Backup\BackupFailedException;
use App\Services\Backup\BackupProgress;
use App\Services\Backup\BackupTools;
use App\Services\Backup\Strategies\PostgreSqlBackupStrategy;
use App\Services\Database\DatabaseConnectionManager;
use Illuminate\Filesystem\Filesystem;
use Tests\Fixtures\Backup\RecordingToolProcess;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\TestCase;

class PostgreSqlBackupStrategyTest extends TestCase
{
    private const PASSWORD = 'p:a\\ss';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(ExtensionInspector::class, new CallbackExtensionInspector(static fn (): bool => true));
        $this->dir = storage_path('framework/testing/dbstudio_it_pgstrategy_'.bin2hex(random_bytes(3)));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function strategy(RecordingToolProcess $process, string $version = 'pg_dump (PostgreSQL) 18.1'): PostgreSqlBackupStrategy
    {
        $ext = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
        foreach (['pg_dump', 'pg_restore'] as $tool) {
            file_put_contents($this->dir.DIRECTORY_SEPARATOR.$tool.$ext, '');
        }
        $tools = new BackupTools([
            'pg_dump' => $this->dir.DIRECTORY_SEPARATOR.'pg_dump'.$ext,
            'pg_restore' => $this->dir.DIRECTORY_SEPARATOR.'pg_restore'.$ext,
        ], static fn (): string => $version);

        return new PostgreSqlBackupStrategy($this->app->make(DatabaseConnectionManager::class), $tools, $process, 60);
    }

    private function config(?SslConfig $ssl = null): ConnectionConfig
    {
        return new ConnectionConfig(id: 'profile:1', type: DatabaseType::PostgreSQL, host: '127.0.0.1', port: 5432, username: 'back:up', password: self::PASSWORD, ssl: $ssl ?? new SslConfig(SslMode::Disable));
    }

    private function progress(): BackupProgress
    {
        return new BackupProgress(static function (): void {}, static fn (): bool => false);
    }

    /**
     * @param  list<TableReference>  $tables
     * @return array{command: list<string>, env: array<string, string>, files: array<string, string>, input: string}
     */
    private function backupRun(BackupContent $content, array $tables = [], string $database = 'shop', ?SslConfig $ssl = null): array
    {
        $process = new RecordingToolProcess;
        $part = $this->dir.DIRECTORY_SEPARATOR.'b.dump.part';
        $this->strategy($process)->backup(new BackupContext($this->config($ssl), $database, $tables, $content, '17.2'), $part, $this->progress());

        return $process->runs[0];
    }

    public function test_pg_dump_arguments_per_content_and_scope(): void
    {
        $part = $this->dir.DIRECTORY_SEPARATOR.'b.dump.part';
        $dbname = "--dbname=host='127.0.0.1' port='5432' user='back:up' dbname='shop' connect_timeout='10' application_name='dbstudio-backup' sslmode='disable'";
        $common = ['--format=custom', '--verbose', '--no-password', '--file='.$part, $dbname];

        $this->assertSame($common, array_slice($this->backupRun(BackupContent::Both)['command'], 1));
        $this->assertSame([...$common, '--schema-only', '--table="public"."orders"', '--table="sales"."odd ""name"".*"'], array_slice($this->backupRun(BackupContent::Structure, [
            new TableReference('orders', 'public'),
            new TableReference('odd "name".*', 'sales'),
        ])['command'], 1));
        $this->assertSame([...$common, '--data-only', '--table="public"."orders"'], array_slice($this->backupRun(BackupContent::Data, [new TableReference('orders')])['command'], 1));
    }

    public function test_a_database_name_cannot_change_the_connection(): void
    {
        $run = $this->backupRun(BackupContent::Both, [], "x' host='169.254.169.254");

        $this->assertStringContainsString("dbname='x\\' host=\\'169.254.169.254'", $run['command'][5]);
        $this->assertSame(1, substr_count($run['command'][5], "host='"));
    }

    public function test_pgpass_escapes_and_is_private(): void
    {
        $run = $this->backupRun(BackupContent::Both);

        $this->assertArrayHasKey('PGPASSFILE', $run['env']);
        $this->assertSame("*:*:*:back\\:up:p\\:a\\\\ss\n", $run['files'][$run['env']['PGPASSFILE']]);
        $this->assertFileDoesNotExist($run['env']['PGPASSFILE']);
        foreach ([...$run['command'], ...array_values($run['env'])] as $value) {
            $this->assertStringNotContainsString(self::PASSWORD, $value);
        }
    }

    public function test_tls_files_and_mode_reach_pg_dump(): void
    {
        $run = $this->backupRun(BackupContent::Both, [], 'shop', new SslConfig(SslMode::VerifyCa, 'CA-PEM', 'CERT-PEM', 'KEY-PEM'));
        $dbname = $run['command'][5];

        $this->assertStringContainsString("sslmode='verify-ca'", $dbname);
        foreach (['sslrootcert' => 'CA-PEM', 'sslcert' => 'CERT-PEM', 'sslkey' => 'KEY-PEM'] as $parameter => $pem) {
            $this->assertSame(1, preg_match("/{$parameter}='([^']+)'/", $dbname, $match), $parameter);
            $this->assertSame($pem, $run['files'][stripslashes($match[1] ?? '')] ?? null, $parameter);
        }

        // "require" never gets the CA: libpq would verify with it.
        $require = $this->backupRun(BackupContent::Both, [], 'shop', new SslConfig(SslMode::Require, 'CA-PEM'))['command'][5];
        $this->assertStringNotContainsString('sslrootcert', $require);
        $this->assertStringContainsString("sslmode='require'", $require);
    }

    public function test_restore_arguments_for_modes_and_owners(): void
    {
        $file = $this->dir.DIRECTORY_SEPARATOR.'x.dump';
        file_put_contents($file, 'PGDMP');
        $dbname = "--dbname=host='127.0.0.1' port='5432' user='back:up' dbname='shop_restored' connect_timeout='10' application_name='dbstudio-backup' sslmode='disable'";

        $cases = [
            // content, into the original, keep owners, expected options
            [BackupContent::Both, false, false, ['--no-owner', '--no-privileges']],
            [BackupContent::Both, true, true, ['--clean', '--if-exists']],
            [BackupContent::Data, true, false, ['--data-only', '--no-owner', '--no-privileges']],
            [BackupContent::Structure, false, true, []],
        ];
        foreach ($cases as [$content, $original, $keepOwners, $extra]) {
            $process = new RecordingToolProcess;
            $this->strategy($process)->restore(new RestoreContext($this->config(), 'shop_restored', $content, [], $keepOwners, DatabaseType::PostgreSQL, $original), $file, $this->progress());
            $this->assertSame(['--verbose', '--no-password', $dbname, ...$extra, $file], array_slice($process->runs[0]['command'], 1), $content->value.($original ? ' original' : ''));
        }
    }

    public function test_ignored_errors_are_warnings_and_other_failures_fail(): void
    {
        $file = $this->dir.DIRECTORY_SEPARATOR.'x.dump';
        file_put_contents($file, 'PGDMP');
        $context = new RestoreContext($this->config(), 'shop_restored', BackupContent::Both, [], false, DatabaseType::PostgreSQL);

        $warned = new RecordingToolProcess(stderr: [
            'pg_restore: creating TABLE "public.orders"',
            'pg_restore: error: could not execute query: ERROR:  role "app" does not exist',
            'pg_restore: warning: errors ignored on restore: 1',
        ], exitCode: 1);
        $outcome = $this->strategy($warned)->restore($context, $file, $this->progress());
        $this->assertSame(['pg_restore: error: could not execute query: ERROR:  role "app" does not exist'], $outcome->warnings);

        $failed = new RecordingToolProcess(stderr: ['pg_restore: error: could not open input file: Permission denied'], exitCode: 1);
        try {
            $this->strategy($failed)->restore($context, $file, $this->progress());
            $this->fail('Expected a failure.');
        } catch (BackupFailedException $exception) {
            $this->assertSame('restore_failed', $exception->errorCode());
            $this->assertSame('pg_restore failed: pg_restore: error: could not open input file: Permission denied', $exception->getMessage());
        }
    }

    public function test_pg_dump_older_than_the_server_refuses_before_running(): void
    {
        $process = new RecordingToolProcess;

        try {
            $this->strategy($process, 'pg_dump (PostgreSQL) 15.4')->backup(new BackupContext($this->config(), 'shop', [], BackupContent::Both, '17.2'), $this->dir.DIRECTORY_SEPARATOR.'o.part', $this->progress());
            $this->fail('Expected a refusal.');
        } catch (BackupFailedException $exception) {
            $this->assertSame('pg_dump 15 cannot dump a PostgreSQL 17 server', $exception->getMessage());
        }
        $this->assertSame([], $process->runs);
    }
}
