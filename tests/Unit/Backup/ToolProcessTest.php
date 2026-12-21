<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Exceptions\Backup\BackupFailedException;
use App\Services\Backup\Process\ToolProcess;
use App\Services\Backup\Process\ToolWorkspace;
use RuntimeException;
use Tests\TestCase;

class ToolProcessTest extends TestCase
{
    private const SECRET = 'S3cr3t-Pa55';

    /**
     * @return list<string>
     */
    private function tool(string $mode = 'echo'): array
    {
        return [PHP_BINARY, base_path('tests/Fixtures/Backup/fake-tool.php'), $mode];
    }

    public function test_secrets_never_reach_arguments_output_or_leftover_files(): void
    {
        $workspace = ToolWorkspace::create(storage_path('framework/testing/dbstudio_it_work'));
        $optionFile = $workspace->file('my.cnf', "[client]\npassword=".self::SECRET."\n");
        $this->assertStringEqualsFile($optionFile, "[client]\npassword=".self::SECRET."\n");

        $command = [...$this->tool(), '--defaults-extra-file='.$optionFile];
        $stdout = '';
        $stderr = [];
        $result = (new ToolProcess)->run(
            $command,
            ['FAKE_SECRET' => self::SECRET],
            ["line one\n", "line two\n"],
            static function (string $line) use (&$stderr): void {
                $stderr[] = $line;
            },
            static function (): void {},
            30,
            static function (string $chunk) use (&$stdout): void {
                $stdout .= $chunk;
            },
            [self::SECRET],
        );

        $this->assertSame(0, $result->exitCode);
        foreach ($command as $argument) {
            $this->assertStringNotContainsString(self::SECRET, $argument);
        }
        $this->assertStringContainsString('IN line one', $stdout);
        $this->assertStringContainsString('IN line two', $stdout);
        $this->assertSame(['connecting with password [redacted]', 'second line'], $stderr);
        $this->assertSame(['connecting with password [redacted]', 'second line'], $result->stderrTail);

        $workspace->destroy();
        $this->assertDirectoryDoesNotExist($workspace->path);

        // Destroyed after an exception thrown while the tool runs, too.
        $second = ToolWorkspace::create(storage_path('framework/testing/dbstudio_it_work'));
        $second->file('pgpass', 'h:1:*:u:'.self::SECRET);
        try {
            $second->guard(fn () => (new ToolProcess)->run($this->tool('sleep'), [], null, static function (): void {}, static function (): void {
                throw new RuntimeException('stop');
            }, 30));
            $this->fail('Expected the check to stop the tool.');
        } catch (RuntimeException $exception) {
            $this->assertSame('stop', $exception->getMessage());
        }
        $this->assertDirectoryDoesNotExist($second->path);
    }

    public function test_check_can_stop_a_running_tool(): void
    {
        $started = microtime(true);
        $calls = 0;

        try {
            (new ToolProcess)->run($this->tool('sleep'), [], null, static function (): void {}, static function () use (&$calls, $started): void {
                $calls++;
                if (microtime(true) - $started > 1) {
                    throw new RuntimeException('cancelled');
                }
            }, 60);
            $this->fail('Expected cancel.');
        } catch (RuntimeException $exception) {
            $this->assertSame('cancelled', $exception->getMessage());
        }

        $this->assertLessThan(8, microtime(true) - $started);
        $this->assertGreaterThan(1, $calls);
    }

    public function test_timeout_stops_the_tool(): void
    {
        $started = microtime(true);

        try {
            (new ToolProcess)->run($this->tool('sleep'), [], null, static function (): void {}, static function (): void {}, 1);
            $this->fail('Expected a timeout.');
        } catch (BackupFailedException $exception) {
            $this->assertSame('timeout', $exception->errorCode());
        }

        $this->assertLessThan(8, microtime(true) - $started);
    }

    public function test_a_failed_exit_is_returned(): void
    {
        $result = (new ToolProcess)->run($this->tool('fail'), [], null, static function (): void {}, static function (): void {}, 30);

        $this->assertSame(3, $result->exitCode);
    }
}
