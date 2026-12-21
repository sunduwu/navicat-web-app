<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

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
use App\Services\Backup\BackupStrategyFactory;
use App\Services\Backup\BackupTools;
use App\Services\Backup\Process\ToolProcess;
use App\Services\Backup\Strategies\MySqlBackupStrategy;
use App\Services\Backup\Strategies\MySqlOptionFile;
use App\Services\Database\DatabaseConnectionManager;
use Illuminate\Filesystem\Filesystem;
use Tests\Fixtures\Backup\RecordingToolProcess;
use Tests\TestCase;

class MySqlBackupStrategyTest extends TestCase
{
    private const PASSWORD = 'pa#ss"w\'ord';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/dbstudio_it_mysqlstrategy_'.bin2hex(random_bytes(3)));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function strategy(ToolProcess $process, string $versionOutput = 'mysqldump  Ver 10.19 Distrib 10.4.32-MariaDB, for Win64'): MySqlBackupStrategy
    {
        $ext = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
        foreach (['mysqldump', 'mysql'] as $tool) {
            file_put_contents($this->dir.DIRECTORY_SEPARATOR.$tool.$ext, '');
        }
        $tools = new BackupTools([
            'mysqldump' => $this->dir.DIRECTORY_SEPARATOR.'mysqldump'.$ext,
            'mysql' => $this->dir.DIRECTORY_SEPARATOR.'mysql'.$ext,
        ], static fn (): string => $versionOutput);

        return new MySqlBackupStrategy($this->app->make(DatabaseConnectionManager::class), $tools, $process, 60);
    }

    private function config(): ConnectionConfig
    {
        return new ConnectionConfig(id: 'profile:1', type: DatabaseType::MariaDB, host: '127.0.0.1', port: 3307, username: 'backup', password: self::PASSWORD);
    }

    /**
     * @param  list<string>  $tables
     */
    private function context(BackupContent $content, array $tables = []): BackupContext
    {
        return new BackupContext($this->config(), 'shop', array_map(static fn (string $name): TableReference => new TableReference($name), $tables), $content, '10.4.32-MariaDB');
    }

    private function progress(): BackupProgress
    {
        return new BackupProgress(static function (): void {}, static fn (): bool => false);
    }

    /**
     * @return list<string>
     */
    private function backupArguments(BackupContext $context, bool $mariaDb = true): array
    {
        $process = new RecordingToolProcess;
        $this->strategy($process, $mariaDb ? 'mysqldump  Ver 10.19 Distrib 10.4.32-MariaDB' : 'mysqldump  Ver 8.0.36 for Linux')
            ->backup($context, $this->dir.DIRECTORY_SEPARATOR.'out.sql.gz.part', $this->progress());

        $command = $process->runs[0]['command'];
        $this->assertStringEndsWith('mysqldump'.(PHP_OS_FAMILY === 'Windows' ? '.exe' : ''), $command[0]);
        $this->assertMatchesRegularExpression('/^--defaults-extra-file=.+my\.cnf$/', $command[1]);

        return array_slice($command, 2);
    }

    public function test_backup_arguments_per_content_and_scope(): void
    {
        $common = ['--single-transaction', '--hex-blob', '--default-character-set=utf8mb4', '--no-tablespaces', '--verbose'];

        $this->assertSame(
            [...$common, '--routines', '--triggers', '--events', 'shop'],
            $this->backupArguments($this->context(BackupContent::Both)),
        );
        $this->assertSame(
            [...$common, '--triggers', '--no-data', 'shop', 'orders', 'odd name'],
            $this->backupArguments($this->context(BackupContent::Structure, ['orders', 'odd name'])),
        );
        $this->assertSame(
            [...$common, '--no-create-info', '--skip-triggers', '--no-create-db', 'shop', 'orders'],
            $this->backupArguments($this->context(BackupContent::Data, ['orders'])),
        );
        // A MySQL client also leaves GTIDs out, so the dump loads into another server.
        $this->assertSame(
            [...$common, '--set-gtid-purged=OFF', '--routines', '--triggers', '--events', 'shop'],
            $this->backupArguments($this->context(BackupContent::Both), mariaDb: false),
        );
    }

    public function test_option_like_and_unknown_names_never_become_arguments(): void
    {
        $known = ['orders', '-x', '--result-file=/tmp/a', "it's \"odd\""];

        try {
            BackupStrategyFactory::validateNames($known, 'shop', ['orders', 'missing']);
            $this->fail('Unknown table accepted.');
        } catch (BackupFailedException $exception) {
            $this->assertSame('Table missing does not exist in shop.', $exception->getMessage());
        }

        BackupStrategyFactory::validateNames($known, 'shop', ['-x', "it's \"odd\""]);

        foreach (['-x', '--result-file=/tmp/a'] as $name) {
            $process = new RecordingToolProcess;
            try {
                $this->strategy($process)->backup($this->context(BackupContent::Both, [$name]), $this->dir.DIRECTORY_SEPARATOR.'x.part', $this->progress());
                $this->fail("{$name} reached mysqldump.");
            } catch (BackupFailedException $exception) {
                $this->assertSame('Names that begin with “-” cannot be backed up by mysqldump.', $exception->getMessage());
            }
            $this->assertSame([], $process->runs);
        }

        $process = new RecordingToolProcess;
        try {
            $this->strategy($process)->backup(new BackupContext($this->config(), '-shop', [], BackupContent::Both, null), $this->dir.DIRECTORY_SEPARATOR.'x.part', $this->progress());
            $this->fail('A database name beginning with - reached mysqldump.');
        } catch (BackupFailedException) {
            $this->assertSame([], $process->runs);
        }

        // A name with a line break could put client commands ("\\! cmd") into the dump's comments.
        $process = new RecordingToolProcess;
        try {
            $this->strategy($process)->backup($this->context(BackupContent::Both, ["x\n\\! calc"]), $this->dir.DIRECTORY_SEPARATOR.'x.part', $this->progress());
            $this->fail('A name with a line break reached mysqldump.');
        } catch (BackupFailedException $exception) {
            $this->assertSame('unsafe_name', $exception->errorCode());
            $this->assertSame([], $process->runs);
        }

        $arguments = $this->backupArguments($this->context(BackupContent::Both, ["it's \"odd\""]));
        $this->assertSame(['shop', "it's \"odd\""], array_slice($arguments, -2));
    }

    public function test_password_only_in_the_option_file(): void
    {
        $process = new RecordingToolProcess;
        $this->strategy($process)->backup($this->context(BackupContent::Both), $this->dir.DIRECTORY_SEPARATOR.'p.part', $this->progress());

        $run = $process->runs[0];
        foreach ([...$run['command'], ...array_values($run['env'])] as $value) {
            $this->assertStringNotContainsString(self::PASSWORD, $value);
        }

        $optionFile = $run['files'][substr($run['command'][1], strlen('--defaults-extra-file='))];
        $this->assertStringStartsWith("[client]\n", $optionFile);
        // No TLS settings on this connection: MariaDB's client is told not to use TLS.
        $this->assertSame(['user' => 'backup', 'password' => self::PASSWORD, 'host' => '127.0.0.1', 'port' => '3307', 'skip-ssl' => ''], MySqlOptionFile::parse($optionFile));
        $this->assertFileDoesNotExist(substr($run['command'][1], strlen('--defaults-extra-file=')), 'The option file is removed after the run.');
    }

    public function test_option_file_values_round_trip(): void
    {
        foreach (['plain', 'has#hash', 'dq"x#y', "sq'x#y", ' lead and trail ', 'back\\slash', "tab\tx", 'a"b\'c', 'a"b\'c#d'] as $value) {
            $this->assertSame(['password' => $value], MySqlOptionFile::parse(MySqlOptionFile::build(['password' => $value])), $value);
        }

        $this->expectException(BackupFailedException::class);
        // Both kinds of quotes around "#": no quoting reads back the same.
        MySqlOptionFile::build(['password' => '\'#"#\'']);
    }

    public function test_definers_are_stripped_only_without_keep_owners(): void
    {
        $line = "/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */\n";
        $this->assertSame("/*!50013 SQL SECURITY DEFINER */\n", MySqlBackupStrategy::stripDefiner($line));
        $this->assertSame("CREATE PROCEDURE `p`()\n", MySqlBackupStrategy::stripDefiner("CREATE DEFINER='app'@'%' PROCEDURE `p`()\n"));
        // Row data is never touched.
        $insert = "INSERT INTO `t` VALUES ('DEFINER=`x`@`y` ');\n";
        $this->assertSame($insert, MySqlBackupStrategy::stripDefiner($insert));

        $file = $this->dir.DIRECTORY_SEPARATOR.'dump.sql.gz';
        file_put_contents($file, (string) gzencode("CREATE DEFINER=`root`@`localhost` TRIGGER t1 BEFORE INSERT ON t FOR EACH ROW SET @a = 1;\n"));

        foreach ([true, false] as $keepOwners) {
            $process = new RecordingToolProcess;
            $outcome = $this->strategy($process)->restore(
                new RestoreContext($this->config(), 'shop_restored', BackupContent::Both, [], $keepOwners, DatabaseType::MariaDB),
                $file,
                $this->progress(),
            );
            $this->assertSame([], $outcome->warnings);
            $this->assertSame(['--default-character-set=utf8mb4', '--binary-mode', '--database=shop_restored'], array_slice($process->runs[0]['command'], 2));
            $this->assertSame(
                $keepOwners ? "CREATE DEFINER=`root`@`localhost` TRIGGER t1 BEFORE INSERT ON t FOR EACH ROW SET @a = 1;\n" : "CREATE TRIGGER t1 BEFORE INSERT ON t FOR EACH ROW SET @a = 1;\n",
                $process->runs[0]['input'],
            );
        }
    }

    public function test_tls_settings_reach_the_tool_as_private_files(): void
    {
        $tls = new SslConfig(SslMode::VerifyFull, 'CA-PEM', 'CERT-PEM', 'KEY-PEM');
        $config = new ConnectionConfig(id: 'profile:1', type: DatabaseType::MySQL, host: '127.0.0.1', port: 3306, username: 'u', password: 'p', ssl: $tls);

        foreach (['mysqldump  Ver 8.0.36 for Linux' => ['ssl-mode' => 'VERIFY_IDENTITY'], 'mysqldump  Ver 10.19 Distrib 10.4.32-MariaDB' => ['ssl' => '', 'ssl-verify-server-cert' => '']] as $version => $expected) {
            $process = new RecordingToolProcess;
            $this->strategy($process, $version)->backup(new BackupContext($config, 'shop', [], BackupContent::Both, null), $this->dir.DIRECTORY_SEPARATOR.'t.part', $this->progress());

            $run = $process->runs[0];
            $options = MySqlOptionFile::parse($run['files'][substr($run['command'][1], strlen('--defaults-extra-file='))]);
            foreach (['ca' => 'CA-PEM', 'cert' => 'CERT-PEM', 'key' => 'KEY-PEM'] as $kind => $pem) {
                $this->assertSame($pem, $run['files'][$options['ssl-'.$kind]] ?? null, $kind);
                $this->assertFileDoesNotExist($options['ssl-'.$kind]);
            }
            foreach ($expected as $name => $value) {
                $this->assertSame($value, $options[$name] ?? null, $version.' '.$name);
            }
        }

        $this->expectExceptionMessage('Verifying the server needs its CA certificate.');
        $noCa = new ConnectionConfig(id: 'profile:1', type: DatabaseType::MySQL, host: '127.0.0.1', port: 3306, username: 'u', password: 'p', ssl: new SslConfig(SslMode::VerifyCa));
        $this->strategy(new RecordingToolProcess)->backup(new BackupContext($noCa, 'shop', [], BackupContent::Both, null), $this->dir.DIRECTORY_SEPARATOR.'t.part', $this->progress());
    }

    public function test_a_failed_tool_fails_with_its_scrubbed_error(): void
    {
        $process = new RecordingToolProcess(stderr: ['mysqldump: Got error: 1045: Access denied for user (using password: '.self::PASSWORD.')'], exitCode: 2);

        try {
            $this->strategy($process)->backup($this->context(BackupContent::Both), $this->dir.DIRECTORY_SEPARATOR.'f.part', $this->progress());
            $this->fail('Expected a failure.');
        } catch (BackupFailedException $exception) {
            $this->assertSame('backup_failed', $exception->errorCode());
            $this->assertStringContainsString('Access denied', $exception->getMessage());
            $this->assertStringNotContainsString(self::PASSWORD, $exception->getMessage());
        }
    }
}
