<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    public function test_defensive_headers_are_sent(): void
    {
        $this->get('/login')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
    }

    public function test_csp_uses_a_nonce_shared_with_inline_scripts(): void
    {
        config(['security.csp.enabled' => true]);

        $response = $this->get('/login');

        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-([A-Za-z0-9]+)'/", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);

        $this->assertSame(1, preg_match("/'nonce-([A-Za-z0-9]+)'/", $csp, $matches));
        $this->assertStringContainsString('nonce="'.($matches[1] ?? '').'"', (string) $response->getContent());
    }

    public function test_csp_can_be_disabled_for_local_development(): void
    {
        config(['security.csp.enabled' => false]);

        $this->get('/login')->assertHeaderMissing('Content-Security-Policy');
    }
}
