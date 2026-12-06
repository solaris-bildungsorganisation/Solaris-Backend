<?php

namespace Tests\Feature\Api\V1\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class RateLimitBypassTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('login-auth');
    }

    public function test_login_is_throttled_even_when_email_field_changes(): void
    {
        $limit = (int) config('solaris.rate_limits.login_per_minute');

        for ($i = 0; $i < $limit; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'identifier' => 'victim@example.com',
                'email' => "random{$i}@example.com",
                'password' => 'wrong-password',
            ]);
        }

        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'victim@example.com',
            'email' => 'another@example.com',
            'password' => 'wrong-password',
        ])->assertStatus(429);
    }

    public function test_forgot_password_is_throttled_even_when_email_field_changes(): void
    {
        $limit = (int) config('solaris.rate_limits.code_per_minute');

        for ($i = 0; $i < $limit; $i++) {
            $this->postJson('/api/v1/auth/password/forgot', [
                'identifier' => 'victim@example.com',
                'email' => "random{$i}@example.com",
            ]);
        }

        $this->postJson('/api/v1/auth/password/forgot', [
            'identifier' => 'victim@example.com',
            'email' => 'another@example.com',
        ])->assertStatus(429);
    }
}
