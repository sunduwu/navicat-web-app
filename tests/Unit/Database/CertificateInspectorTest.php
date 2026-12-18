<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Services\Database\CertificateInspector;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Tls\TestCertificates;

class CertificateInspectorTest extends TestCase
{
    private function refused(callable $call): string
    {
        try {
            $call();
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        }

        $this->fail('Expected a refusal.');
    }

    public function test_a_certificate_is_described(): void
    {
        $ca = TestCertificates::ca();
        $server = TestCertificates::signed($ca, 'db.example.test');

        $info = (new CertificateInspector)->certificate($server['cert']);

        $this->assertSame('CN=db.example.test', $info->subject);
        $this->assertSame('CN=DB Studio Test CA', $info->issuer);
        $this->assertTrue($info->expiresAt->isFuture());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $info->sha256);
        $this->assertSame(['subject', 'issuer', 'expiresAt', 'sha256'], array_keys($info->toArray()));
    }

    public function test_what_is_not_a_certificate_is_refused(): void
    {
        $inspector = new CertificateInspector;
        $ca = TestCertificates::ca();

        $this->assertStringContainsString('not a PEM certificate', $this->refused(fn () => $inspector->certificate('garbage')));
        $this->assertStringContainsString('not a PEM certificate', $this->refused(fn () => $inspector->certificate($ca['key'])));
        $this->assertStringContainsString('64 KB', $this->refused(fn () => $inspector->certificate(str_repeat('a', 65537))));
    }

    public function test_a_key_must_match_its_certificate(): void
    {
        $inspector = new CertificateInspector;
        $ca = TestCertificates::ca();
        $client = TestCertificates::signed($ca, 'client');
        $other = TestCertificates::signed($ca, 'other');

        $inspector->assertKey($client['key'], $client['cert']);
        $inspector->assertKey($client['key'], null);

        $this->assertStringContainsString('does not belong to the client certificate', $this->refused(fn () => $inspector->assertKey($other['key'], $client['cert'])));
        $this->assertStringContainsString('not a PEM private key', $this->refused(fn () => $inspector->assertKey($client['cert'], null)));
        $this->assertSame('A key protected by a passphrase is not supported.', $this->refused(fn () => $inspector->assertKey(TestCertificates::encryptedKey(), null)));
        $this->assertStringContainsString('64 KB', $this->refused(fn () => $inspector->assertKey(str_repeat('a', 65537), null)));
    }

    public function test_refusals_never_echo_the_value(): void
    {
        $key = TestCertificates::ca()['key'];

        $this->assertStringNotContainsString('PRIVATE KEY', $this->refused(fn () => (new CertificateInspector)->certificate($key)));
    }
}
