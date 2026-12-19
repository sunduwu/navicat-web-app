<?php

declare(strict_types=1);

namespace Tests\Unit\Ssh;

use App\Services\Database\Ssh\SshEnvironment;
use PHPUnit\Framework\TestCase;

final class SshEnvironmentTest extends TestCase
{
    public function test_the_system_variables_ssh_needs_are_passed_from_the_real_environment(): void
    {
        $env = SshEnvironment::forChild(['SystemRoot' => 'C:\\Windows', 'PATH' => 'C:\\bin', 'USERPROFILE' => 'C:\\Users\\app', 'HOME' => '/home/app'], ['DISPLAY' => 'none']);

        $this->assertSame('C:\\Windows', $env['SystemRoot']);
        $this->assertSame('C:\\bin', $env['PATH']);
        $this->assertSame('C:\\Users\\app', $env['USERPROFILE']);
        $this->assertSame('/home/app', $env['HOME']);
        $this->assertSame('none', $env['DISPLAY']);
    }

    public function test_everything_else_is_removed_so_secrets_never_reach_ssh(): void
    {
        $env = SshEnvironment::forChild(['PATH' => '/bin', 'APP_KEY' => 'base64:secret', 'DB_PASSWORD' => 'x', 'HTTP_COOKIE' => 'session'], []);

        $this->assertFalse($env['APP_KEY']);
        $this->assertFalse($env['DB_PASSWORD']);
        $this->assertFalse($env['HTTP_COOKIE']);
        $this->assertSame('/bin', $env['PATH']);
    }

    public function test_names_are_matched_without_case_on_windows_style_keys(): void
    {
        $env = SshEnvironment::forChild(['Path' => 'C:\\bin', 'SYSTEMROOT' => 'C:\\Windows'], []);

        $this->assertSame('C:\\bin', $env['Path']);
        $this->assertSame('C:\\Windows', $env['SYSTEMROOT']);
    }

    public function test_the_extra_variables_win_over_the_environment(): void
    {
        $env = SshEnvironment::forChild(['SSH_ASKPASS' => '/usr/bin/other', 'PATH' => '/bin'], ['SSH_ASKPASS' => '/app/askpass']);

        $this->assertSame('/app/askpass', $env['SSH_ASKPASS']);
    }
}
