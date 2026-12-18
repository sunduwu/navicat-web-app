<?php

declare(strict_types=1);

namespace Tests\Integration\Drivers;

use App\Contracts\Database\ConnectionLifecycleInterface;
use App\Data\Database\Connection\ConnectionConfig;
use App\Data\Database\Connection\ConnectionTestResult;
use App\Data\Database\Connection\SslConfig;
use App\Drivers\Pdo\TlsFiles;
use App\Enums\SslMode;
use App\Exceptions\Database\DatabaseConnectionException;

/**
 * TLS modes against a server that uses the test certificates of
 * scripts/tls/make-test-certificates.php (DB_IT_TLS_DIR, DB_IT_TLS_<ENGINE>_*), with the
 * name "localhost" in its certificate. Skipped when those are not set.
 */
trait TlsIntegration
{
    /** "MARIADB" or "PGSQL": the DB_IT_TLS_<name>_* keys. */
    abstract protected function tlsEnvName(): string;

    private ?string $tlsDirectory = null;

    /**
     * @param  array{ca?: string, cert?: string, key?: string}  $files  Names of files in DB_IT_TLS_DIR.
     */
    protected function tlsConfig(SslMode $mode, array $files = [], ?string $host = null, ?string $username = null): ConnectionConfig
    {
        $directory = $this->env('DB_IT_TLS_DIR');
        $prefix = 'DB_IT_TLS_'.$this->tlsEnvName();

        if (! extension_loaded($this->requiredExtension())) {
            $this->markTestSkipped(sprintf('PHP extension %s is not loaded.', $this->requiredExtension()));
        }

        if ($directory === null || $directory === '' || ! is_file(rtrim($directory, '\\/').'/ca.pem') || ($this->env($prefix.'_PORT') ?? '') === '') {
            $this->markTestSkipped('DB_IT_TLS_DIR and '.$prefix.'_* are not set (see docs/phase-8a-sqlserver-ssl.md).');
        }

        $read = static fn (?string $name): ?string => $name === null ? null : (string) file_get_contents(rtrim($directory, '\\/').'/'.$name);

        return new ConnectionConfig(
            id: 'profile:tls',
            type: $this->makeDriver()->type(),
            host: $host ?? ($this->env($prefix.'_HOST') ?: 'localhost'),
            port: (int) $this->env($prefix.'_PORT'),
            username: $username ?? (string) $this->env($prefix.'_USERNAME'),
            password: (string) $this->env($prefix.'_PASSWORD'),
            database: null,
            connectTimeoutSeconds: 5,
            queryTimeoutSeconds: 10,
            ssl: new SslConfig($mode, $read($files['ca'] ?? null), $read($files['cert'] ?? null), $read($files['key'] ?? null)),
        );
    }

    protected function tlsConnect(ConnectionConfig $config): ConnectionTestResult
    {
        $this->tlsDirectory ??= sys_get_temp_dir().DIRECTORY_SEPARATOR.'dbstudio_it_tls_'.bin2hex(random_bytes(4));
        TlsFiles::useDirectory($this->tlsDirectory);
        $driver = $this->makeDriver();
        $this->assertInstanceOf(ConnectionLifecycleInterface::class, $driver);

        try {
            $driver->connect($config);

            return $driver->testConnection();
        } finally {
            $driver->disconnect();
            TlsFiles::useDirectory(null);
            $this->assertSame([], glob($this->tlsDirectory.DIRECTORY_SEPARATOR.'*') ?: [], 'A TLS file was left on disk.');
        }
    }

    protected function assertTlsRefused(ConnectionConfig $config): string
    {
        try {
            $this->tlsConnect($config);
        } catch (DatabaseConnectionException $exception) {
            $this->assertStringNotContainsString('BEGIN', $exception->getMessage());

            return $exception->getMessage();
        }

        $this->fail('The connection should have been refused.');
    }

    public function test_tls_prefer_encrypts_when_the_server_offers_it(): void
    {
        $this->assertTrue($this->tlsConnect($this->tlsConfig(SslMode::Prefer))->encrypted);
    }

    public function test_tls_require_encrypts_without_checking_the_certificate(): void
    {
        $this->assertTrue($this->tlsConnect($this->tlsConfig(SslMode::Require))->encrypted);
        // An uploaded CA that did not sign the server is not used in this mode.
        $this->assertTrue($this->tlsConnect($this->tlsConfig(SslMode::Require, ['ca' => 'wrong-ca.pem']))->encrypted);
    }

    public function test_tls_verify_full_accepts_the_right_server(): void
    {
        $this->assertTrue($this->tlsConnect($this->tlsConfig(SslMode::VerifyFull, ['ca' => 'ca.pem']))->encrypted);
    }

    public function test_tls_verify_full_refuses_a_server_signed_by_another_ca(): void
    {
        $message = $this->assertTlsRefused($this->tlsConfig(SslMode::VerifyFull, ['ca' => 'wrong-ca.pem']));

        $this->assertMatchesRegularExpression('/certificate/i', $message);
    }

    public function test_tls_verify_full_refuses_a_host_not_in_the_certificate(): void
    {
        $this->assertTlsRefused($this->tlsConfig(SslMode::VerifyFull, ['ca' => 'ca.pem'], host: '127.0.0.1'));
    }

    public function test_tls_verify_full_without_a_ca_is_refused(): void
    {
        $this->assertStringContainsString('CA certificate', $this->assertTlsRefused($this->tlsConfig(SslMode::VerifyFull)));
    }
}
