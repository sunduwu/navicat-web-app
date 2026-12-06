<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\SshTunnelConfig;
use App\Data\Database\Connection\SslConfig;
use App\Enums\DatabaseType;
use App\Enums\SslMode;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

class ConnectionConfigTest extends TestCase
{
    private function config(string $password = 'S3cret-Pa55'): ConnectionConfig
    {
        return new ConnectionConfig(
            id: 'profile:1',
            type: DatabaseType::MySQL,
            host: 'db.internal',
            username: 'app',
            password: $password,
            database: 'shop',
            ssh: new SshTunnelConfig('bastion', 22, 'ops', 'ssh-Secret', 'PRIVATE KEY DATA', 'key-Pass'),
        );
    }

    public function test_secrets_never_appear_in_json_dumps_or_exports(): void
    {
        $config = $this->config();

        foreach ([json_encode($config), print_r($config, true), var_export($config->toRedactedArray(), true)] as $output) {
            $this->assertIsString($output);
            $this->assertStringNotContainsString('S3cret-Pa55', $output);
            $this->assertStringNotContainsString('ssh-Secret', $output);
            $this->assertStringNotContainsString('PRIVATE KEY DATA', $output);
            $this->assertStringNotContainsString('key-Pass', $output);
        }

        $this->assertSame('S3cret-Pa55', $config->password());
    }

    public function test_serialization_is_refused(): void
    {
        $this->expectException(LogicException::class);

        serialize($this->config());
    }

    public function test_ssh_settings_cannot_be_serialized_either(): void
    {
        $this->expectException(LogicException::class);

        serialize(new SshTunnelConfig('bastion', 22, 'ops', 'pw'));
    }

    public function test_with_methods_return_modified_copies(): void
    {
        $config = $this->config();
        $other = $config->withDatabase('billing')->withTimeouts(5, 7);

        $this->assertSame('shop', $config->database);
        $this->assertSame('billing', $other->database);
        $this->assertSame([5, 7], [$other->connectTimeoutSeconds, $other->queryTimeoutSeconds]);
        $this->assertSame('S3cret-Pa55', $other->password());
    }

    public function test_connect_host_prefers_the_validated_address_unless_tls_checks_the_hostname(): void
    {
        $config = new ConnectionConfig('a', DatabaseType::PostgreSQL, host: 'db.example.com');

        $this->assertSame('db.example.com', $config->connectHost());
        $this->assertSame('10.0.0.5', $config->withResolvedAddress('10.0.0.5')->connectHost());

        $verified = new ConnectionConfig('a', DatabaseType::PostgreSQL, host: 'db.example.com', ssl: new SslConfig(SslMode::VerifyFull), resolvedAddress: '10.0.0.5');
        $this->assertSame('db.example.com', $verified->connectHost());
    }

    public function test_effective_port_falls_back_to_engine_default(): void
    {
        $this->assertSame(5432, (new ConnectionConfig('a', DatabaseType::PostgreSQL, host: 'h'))->effectivePort());
        $this->assertSame(6000, (new ConnectionConfig('a', DatabaseType::PostgreSQL, host: 'h', port: 6000))->effectivePort());
    }

    public function test_fingerprint_changes_when_any_setting_including_the_password_changes(): void
    {
        $key = 'test-key';

        $this->assertSame($this->config()->fingerprint($key), $this->config()->fingerprint($key));
        $this->assertNotSame($this->config()->fingerprint($key), $this->config('other')->fingerprint($key));
        $this->assertStringNotContainsString('S3cret', $this->config()->fingerprint($key));
    }

    public function test_invalid_values_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ConnectionConfig('a', DatabaseType::MySQL, host: 'h', port: 70000);
    }
}
