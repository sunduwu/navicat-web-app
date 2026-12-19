<?php

declare(strict_types=1);

namespace Tests\Unit\Ssh;

use App\Services\Database\Ssh\SshErrorClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SshErrorClassifierTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function messages(): iterable
    {
        yield 'wrong password' => ["tunnel@203.0.113.10: Permission denied (password).\r\n", 'ssh_auth_failed'];
        yield 'wrong key' => ['tunnel@bastion: Permission denied (publickey,password).', 'ssh_auth_failed'];
        yield 'changed key' => ["@@@@@@@@@@@\n@    WARNING: REMOTE HOST IDENTIFICATION HAS CHANGED!     @\n", 'ssh_host_key_changed'];
        yield 'key mismatch' => ['Host key verification failed.', 'ssh_host_key_changed'];
        yield 'refused' => ['ssh: connect to host 203.0.113.10 port 22: Connection refused', 'ssh_unreachable'];
        yield 'timeout' => ['ssh: connect to host 203.0.113.10 port 22: Connection timed out', 'ssh_unreachable'];
        yield 'unresolved' => ['ssh: Could not resolve hostname nowhere: No such host is known.', 'ssh_unreachable'];
        yield 'open failed' => ['channel 2: open failed: connect failed: Connection refused', 'ssh_forward_failed'];
        yield 'prohibited' => ['channel 2: open failed: administratively prohibited: open failed', 'ssh_forward_failed'];
        yield 'bind' => ['bind [127.0.0.1]:40123: Address already in use', 'ssh_port_taken'];
        yield 'anything else' => ['kex_exchange_identification: read: Connection reset', 'ssh_failed'];
        yield 'empty' => ['', 'ssh_failed'];
    }

    #[DataProvider('messages')]
    public function test_stderr_maps_to_an_error_code(string $stderr, string $code): void
    {
        $this->assertSame($code, SshErrorClassifier::classify($stderr));
    }

    public function test_the_message_names_the_host_and_nothing_from_stderr(): void
    {
        $message = SshErrorClassifier::message('ssh_failed', 'bastion.example.com');

        $this->assertStringContainsString('bastion.example.com', $message);
        $this->assertSame(
            "The SSH server's host key changed. If you expected this, forget the stored key and test again.",
            SshErrorClassifier::message('ssh_host_key_changed', 'bastion.example.com'),
        );
    }
}
