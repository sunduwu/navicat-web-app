<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Contracts\Network\HostResolverInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Enums\DatabaseType;
use App\Exceptions\Database\ConnectionFailedException;
use App\Exceptions\Database\ConnectionNotAllowedException;
use App\Services\Database\ConnectionPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConnectionPolicyTest extends TestCase
{
    private string $sandbox;

    private string $allowed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sandbox = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dbstudio-policy-'.bin2hex(random_bytes(4));
        $this->allowed = $this->sandbox.DIRECTORY_SEPARATOR.'allowed';
        mkdir($this->allowed, 0777, true);
        mkdir($this->sandbox.DIRECTORY_SEPARATOR.'outside');
        touch($this->allowed.DIRECTORY_SEPARATOR.'app.sqlite');
    }

    protected function tearDown(): void
    {
        @unlink($this->allowed.DIRECTORY_SEPARATOR.'app.sqlite');
        @rmdir($this->allowed);
        @rmdir($this->sandbox.DIRECTORY_SEPARATOR.'outside');
        @rmdir($this->sandbox);

        parent::tearDown();
    }

    /**
     * @param  array<string, list<string>>  $dns
     * @param  array<string, mixed>  $network
     */
    private function policy(array $dns = [], array $network = []): ConnectionPolicy
    {
        $resolver = new class($dns) implements HostResolverInterface
        {
            /** @param array<string, list<string>> $dns */
            public function __construct(private readonly array $dns) {}

            public function resolve(string $host): array
            {
                if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
                    return [trim($host, '[]')];
                }

                return $this->dns[$host] ?? [];
            }
        };

        /** @var array{allow_loopback?: bool, allow_private?: bool, allowed_cidrs?: list<string>, blocked_cidrs?: list<string>, allowed_ports?: list<int>} $network */
        $network = $network + ['allow_loopback' => false, 'allow_private' => true];

        return new ConnectionPolicy($resolver, $network, [$this->allowed], [$this->allowed.DIRECTORY_SEPARATOR.'app.sqlite']);
    }

    private function host(string $host): ConnectionConfig
    {
        return new ConnectionConfig('t', DatabaseType::MySQL, host: $host);
    }

    private function file(string $path): ConnectionConfig
    {
        return new ConnectionConfig('t', DatabaseType::SQLite, filePath: $path);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function blockedAddresses(): array
    {
        return [
            'aws/gcp/azure metadata' => ['169.254.169.254'],
            'link-local' => ['169.254.10.1'],
            'alibaba metadata' => ['100.100.100.200'],
            'this network' => ['0.0.0.0'],
            'multicast' => ['224.0.0.1'],
            'broadcast' => ['255.255.255.255'],
            'ipv6 link-local' => ['fe80::1'],
            'aws imds ipv6' => ['fd00:ec2::254'],
            'ipv4-mapped metadata' => ['::ffff:169.254.169.254'],
            'ipv4-mapped metadata (hex)' => ['::ffff:a9fe:a9fe'],
            'bracketed ipv6 link-local' => ['[fe80::1]'],
            'loopback (disabled)' => ['127.0.0.1'],
            'ipv6 loopback (disabled)' => ['::1'],
        ];
    }

    #[DataProvider('blockedAddresses')]
    public function test_dangerous_addresses_are_blocked(string $address): void
    {
        $this->expectException(ConnectionNotAllowedException::class);

        $this->policy()->authorize($this->host($address));
    }

    public function test_metadata_cannot_be_re_enabled_by_an_allow_list(): void
    {
        $this->expectException(ConnectionNotAllowedException::class);

        $this->policy(network: ['allowed_cidrs' => ['0.0.0.0/0']])->authorize($this->host('169.254.169.254'));
    }

    public function test_hostnames_resolving_to_blocked_addresses_are_rejected(): void
    {
        $this->expectException(ConnectionNotAllowedException::class);

        $this->policy(['evil.example.com' => ['169.254.169.254']])->authorize($this->host('evil.example.com'));
    }

    public function test_one_blocked_record_rejects_the_whole_host(): void
    {
        $this->expectException(ConnectionNotAllowedException::class);

        $this->policy(['mixed.example.com' => ['203.0.113.10', '169.254.169.254']])->authorize($this->host('mixed.example.com'));
    }

    public function test_allowed_host_returns_the_validated_address(): void
    {
        $config = $this->policy(['db.example.com' => ['203.0.113.10']])->authorize($this->host('db.example.com'));

        $this->assertSame('203.0.113.10', $config->resolvedAddress);
        $this->assertSame('203.0.113.10', $config->connectHost());
        $this->assertSame('db.example.com', $config->host);
    }

    public function test_loopback_and_private_networks_follow_configuration(): void
    {
        $this->assertSame('127.0.0.1', $this->policy(network: ['allow_loopback' => true])->authorize($this->host('127.0.0.1'))->resolvedAddress);
        $this->assertSame('10.1.2.3', $this->policy()->authorize($this->host('10.1.2.3'))->resolvedAddress);

        $this->expectException(ConnectionNotAllowedException::class);
        $this->policy(network: ['allow_private' => false])->authorize($this->host('10.1.2.3'));
    }

    public function test_port_allow_list(): void
    {
        $policy = $this->policy(network: ['allowed_ports' => [3306, 5432]]);

        $this->assertSame('10.1.2.3', $policy->authorize(new ConnectionConfig('c', DatabaseType::MySQL, host: '10.1.2.3', port: 3306))->resolvedAddress);
        $this->assertSame('10.1.2.3', $policy->authorize(new ConnectionConfig('c', DatabaseType::PostgreSQL, host: '10.1.2.3'))->resolvedAddress, 'Default port 5432 is allowed.');

        $this->expectException(ConnectionNotAllowedException::class);
        $this->expectExceptionMessage('Port 22');
        $policy->authorize(new ConnectionConfig('c', DatabaseType::MySQL, host: '10.1.2.3', port: 22));
    }

    public function test_allow_list_and_block_list(): void
    {
        $policy = $this->policy(network: ['allowed_cidrs' => ['10.20.0.0/16']]);
        $this->assertSame('10.20.1.1', $policy->authorize($this->host('10.20.1.1'))->resolvedAddress);

        try {
            $policy->authorize($this->host('203.0.113.10'));
            $this->fail('Address outside the allow-list was accepted.');
        } catch (ConnectionNotAllowedException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(ConnectionNotAllowedException::class);
        $this->policy(network: ['blocked_cidrs' => ['10.9.0.0/16']])->authorize($this->host('10.9.0.1'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidHosts(): array
    {
        return [
            'empty' => [''],
            'dsn injection' => ['db.example.com;dbname=other'],
            'path' => ['db.example.com/x'],
            'whitespace' => ['db example.com'],
            'userinfo' => ['user:pw@db.example.com'],
        ];
    }

    #[DataProvider('invalidHosts')]
    public function test_malformed_hosts_are_rejected(string $host): void
    {
        $this->expectException(ConnectionNotAllowedException::class);

        $this->policy()->authorize($this->host($host));
    }

    public function test_unresolvable_hosts_fail_to_connect(): void
    {
        $this->expectException(ConnectionFailedException::class);

        $this->policy()->authorize($this->host('nowhere.invalid'));
    }

    public function test_sqlite_files_inside_allowed_directory_are_accepted(): void
    {
        $config = $this->policy()->authorize($this->file($this->allowed.DIRECTORY_SEPARATOR.'new.db'));

        $this->assertSame(realpath($this->allowed).DIRECTORY_SEPARATOR.'new.db', $config->filePath);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function forbiddenFiles(): array
    {
        return [
            'outside directory' => ['{sandbox}/outside/x.db'],
            'path traversal' => ['{allowed}/../outside/x.db'],
            'application database' => ['{allowed}/app.sqlite'],
            'in-memory' => [':memory:'],
            'uri' => ['file:{allowed}/x.db?mode=ro'],
            'stream wrapper' => ['phar://{allowed}/x.db'],
            'missing directory' => ['{allowed}/missing/x.db'],
            'empty' => [''],
        ];
    }

    #[DataProvider('forbiddenFiles')]
    public function test_forbidden_sqlite_paths_are_rejected(string $template): void
    {
        $path = str_replace(['{sandbox}', '{allowed}', '/'], [$this->sandbox, $this->allowed, DIRECTORY_SEPARATOR], $template);

        $this->expectException(ConnectionNotAllowedException::class);

        $this->policy()->authorize($this->file($path));
    }
}
