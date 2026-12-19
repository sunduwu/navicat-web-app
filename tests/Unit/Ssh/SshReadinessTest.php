<?php

declare(strict_types=1);

namespace Tests\Unit\Ssh;

use App\Services\Database\Ssh\SshTunnelFactory;
use PHPUnit\Framework\TestCase;

/**
 * A tunnel is ready when ssh says its listener is up. Probing the port by binding it
 * races ssh for that very port.
 */
final class SshReadinessTest extends TestCase
{
    public function test_ready_once_ssh_reports_the_listener_on_our_port(): void
    {
        $stderr = "Authenticated to 10.0.0.5 ([10.0.0.5]:22) using \"publickey\".\r\n"
            ."debug1: Local connections to 127.0.0.1:47123 forwarded to remote address db:5432\r\n"
            ."debug1: Local forwarding listening on 127.0.0.1 port 47123.\r\n";

        $this->assertTrue(SshTunnelFactory::listenerReady($stderr, 47123));
    }

    public function test_not_ready_before_the_listener_line(): void
    {
        $this->assertFalse(SshTunnelFactory::listenerReady("Authenticated to 10.0.0.5 ([10.0.0.5]:22) using \"publickey\".\n", 47123));
    }

    public function test_another_port_does_not_count(): void
    {
        $this->assertFalse(SshTunnelFactory::listenerReady("debug1: Local forwarding listening on 127.0.0.1 port 471230.\n", 47123));
        $this->assertFalse(SshTunnelFactory::listenerReady("debug1: Local forwarding listening on 127.0.0.1 port 4712.\n", 47123));
    }
}
