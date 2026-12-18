<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Data\Database\Connection\SslConfig;
use App\Drivers\Pdo\TlsFiles;
use App\Enums\SslMode;
use RuntimeException;
use Tests\TestCase;

class TlsFilesTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dbstudio_it_tls_'.bin2hex(random_bytes(4));
        TlsFiles::useDirectory($this->directory);
    }

    protected function tearDown(): void
    {
        TlsFiles::useDirectory(null);
        foreach (glob($this->directory.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->directory);
        parent::tearDown();
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        return glob($this->directory.DIRECTORY_SEPARATOR.'*.pem') ?: [];
    }

    public function test_files_exist_only_while_connecting(): void
    {
        $ssl = new SslConfig(SslMode::VerifyCa, "CA\n", "CERT\n", "KEY\n");

        $seen = TlsFiles::with($ssl, function (array $paths): array {
            $this->assertCount(3, $this->files());

            return [file_get_contents((string) $paths['ca']), file_get_contents((string) $paths['cert']), file_get_contents((string) $paths['key'])];
        });

        $this->assertSame(["CA\n", "CERT\n", "KEY\n"], $seen);
        $this->assertSame([], $this->files());
    }

    public function test_files_are_removed_when_connecting_fails(): void
    {
        $thrown = null;

        try {
            TlsFiles::with(new SslConfig(SslMode::VerifyCa, "CA\n"), function (array $paths): void {
                $this->assertNotNull($paths['ca']);
                $this->assertNull($paths['cert']);
                throw new RuntimeException('connect failed');
            });
        } catch (RuntimeException $exception) {
            $thrown = $exception->getMessage();
        }

        $this->assertSame('connect failed', $thrown);

        $this->assertSame([], $this->files());
    }

    public function test_nothing_is_written_without_files(): void
    {
        $paths = TlsFiles::with(new SslConfig(SslMode::Require), fn (array $paths): array => $paths);

        $this->assertSame(['ca' => null, 'cert' => null, 'key' => null], $paths);
        $this->assertDirectoryDoesNotExist($this->directory);
        $this->assertSame(['ca' => null, 'cert' => null, 'key' => null], TlsFiles::with(null, fn (array $paths): array => $paths));
    }

    public function test_prune_removes_only_old_files(): void
    {
        mkdir($this->directory);
        $old = $this->directory.DIRECTORY_SEPARATOR.'old.pem';
        $new = $this->directory.DIRECTORY_SEPARATOR.'new.pem';
        file_put_contents($old, 'x');
        file_put_contents($new, 'x');
        touch($old, time() - 120);

        $this->assertSame(1, TlsFiles::prune(60));
        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($new);
    }
}
