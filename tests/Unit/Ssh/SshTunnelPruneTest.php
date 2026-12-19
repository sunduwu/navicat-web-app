<?php

declare(strict_types=1);

namespace Tests\Unit\Ssh;

use App\Services\Database\Ssh\SshTunnelFactory;
use PHPUnit\Framework\TestCase;

final class SshTunnelPruneTest extends TestCase
{
    private string $runtime;

    protected function setUp(): void
    {
        parent::setUp();

        $this->runtime = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dbstudio-ssh-prune-'.bin2hex(random_bytes(4));
        mkdir($this->runtime);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->runtime.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            is_dir($file) ? @rmdir($file) : @unlink($file);
        }

        @rmdir($this->runtime);

        parent::tearDown();
    }

    private function factory(): SshTunnelFactory
    {
        return new SshTunnelFactory('/usr/bin/ssh', $this->runtime, '/nowhere', PHP_BINARY);
    }

    private function pidFile(string $name, int $pid, int $age): string
    {
        $path = $this->runtime.DIRECTORY_SEPARATOR.$name.'.pid';
        file_put_contents($path, (string) json_encode(['pid' => $pid, 'started' => time() - $age, 'hash' => str_repeat('0', 64)]));
        touch($path, time() - $age);

        return $path;
    }

    public function test_a_stale_pid_file_of_a_gone_process_is_deleted(): void
    {
        // The highest pid is never a running ssh started by us.
        $stale = $this->pidFile('stale', 2147483646, 3600);

        $this->assertSame(0, $this->factory()->prune(600), 'nothing is stopped');
        $this->assertFileDoesNotExist($stale);
    }

    public function test_a_fresh_pid_file_is_kept(): void
    {
        $fresh = $this->pidFile('fresh', 2147483646, 10);

        $this->factory()->prune(600);

        $this->assertFileExists($fresh);
    }

    public function test_a_process_that_is_not_our_ssh_is_never_stopped(): void
    {
        // This PHP process: alive, but not an ssh with the recorded command line.
        $mine = $this->pidFile('mine', (int) getmypid(), 3600);

        $this->assertSame(0, $this->factory()->prune(600));
        $this->assertFileDoesNotExist($mine);
    }

    public function test_leftover_start_folders_are_removed(): void
    {
        $folder = $this->runtime.DIRECTORY_SEPARATOR.'start-abc';
        mkdir($folder);
        file_put_contents($folder.DIRECTORY_SEPARATOR.'key', 'secret');
        touch($folder, time() - 3600);

        $this->factory()->prune(600);

        $this->assertDirectoryDoesNotExist($folder);
    }
}
