<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Data\Database\Connection\ConnectionConfig;
use App\Enums\DatabaseType;
use App\Support\Database\ErrorMessageSanitizer;
use PHPUnit\Framework\TestCase;

class ErrorMessageSanitizerTest extends TestCase
{
    public function test_it_removes_the_connection_password(): void
    {
        $config = new ConnectionConfig('a', DatabaseType::MySQL, host: 'h', password: 'Hunter2-secret');

        $message = (new ErrorMessageSanitizer)->sanitize('Login failed using Hunter2-secret for app', $config);

        $this->assertSame('Login failed using [redacted] for app', $message);
    }

    public function test_it_removes_dsn_and_uri_secrets(): void
    {
        $sanitizer = new ErrorMessageSanitizer;

        $this->assertSame(
            'could not connect: host=db port=5432 password=[redacted] user=x',
            $sanitizer->sanitize('could not connect: host=db port=5432 password=abcdef user=x'),
        );
        $this->assertSame('PWD=[redacted]', $sanitizer->sanitize("PWD='quoted secret'"));
        $this->assertSame('failed postgres://[redacted]@db:5432/app', $sanitizer->sanitize('failed postgres://app:pw@db:5432/app'));
    }

    public function test_it_normalises_whitespace_bounds_length_and_never_returns_empty(): void
    {
        $sanitizer = new ErrorMessageSanitizer;

        $this->assertSame('a b', $sanitizer->sanitize("a\n\n  b"));
        $this->assertSame(1001, mb_strlen($sanitizer->sanitize(str_repeat('x', 5000))));
        $this->assertSame('The database server returned an error.', $sanitizer->sanitize('   '));
    }
}
