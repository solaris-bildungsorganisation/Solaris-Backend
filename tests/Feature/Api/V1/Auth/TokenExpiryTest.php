<?php

namespace Tests\Feature\Api\V1\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\Concerns\InteractsWithRbac;
use Tests\Concerns\InteractsWithTwoFactor;
use Tests\TestCase;

class TokenExpiryTest extends TestCase
{
    use InteractsWithRbac, InteractsWithTwoFactor, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        $this->travelTo(now()->startOfMinute());
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_token_issued_after_2fa_challenge_has_expiry_date(): void
    {
        $user = $this->userWithRole('learner');
        [$secret] = $this->enableTwoFactor($user);

        $challengeToken = $this->postJson('/api/v1/auth/login', [
            'identifier' => $user->email,
            'password' => self::PASSWORD,
        ])->assertOk()->json('challenge_token');

        $this->postJson('/api/v1/auth/2fa/challenge', [
            'challenge_token' => $challengeToken,
            'code' => $this->totp($secret),
            'device_name' => 'Test device',
        ])->assertOk();

        $token = $user->tokens()->latest('id')->first();

        $this->assertNotNull($token, 'No token was created.');
        $this->assertNotNull($token->expires_at, 'Token has no expiry date (R05-06).');
        $this->assertTrue(
            $token->expires_at->between(now()->addDays(29), now()->addDays(31)),
            'Token expiry should be about 30 days from now.'
        );
    }
}
