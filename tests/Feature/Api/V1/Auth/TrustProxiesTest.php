<?php

namespace Tests\Feature\Api\V1\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrustProxiesTest extends TestCase
{
    use RefreshDatabase;

    public function test_spoofed_forwarded_for_header_does_not_bypass_ip_rate_limit(): void
    {
        $this->assertSpoofedHeaderIsThrottled('http://localhost');
    }

    public function test_forge_host_does_not_make_framework_trust_forwarded_for(): void
    {
        $this->markTestSkipped(
            'R05-05: fails on Laravel 12.70.2 (CVE-2026-142635). Enable after upgrading to 12.73.0+.'
        );

        $this->assertSpoofedHeaderIsThrottled('http://victim.on-forge.com');
    }

    private function assertSpoofedHeaderIsThrottled(string $host): void
    {
        $limit = (int) config('solaris.rate_limits.register_per_minute');

        for ($i = 0; $i < $limit; $i++) {
            $this->withHeaders(['X-Forwarded-For' => "203.0.113.{$i}"])
                ->postJson("{$host}/api/v1/auth/register", [
                    'email' => "spoof{$i}@example.com",
                ]);
        }

        $this->withHeaders(['X-Forwarded-For' => '198.51.100.99'])
            ->postJson("{$host}/api/v1/auth/register", [
                'email' => 'spoof-last@example.com',
            ])
            ->assertStatus(429);
    }
}
