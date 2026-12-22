<?php

namespace Tests\Feature\Api\V1\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\Concerns\InteractsWithRbac;
use Tests\Concerns\InteractsWithTwoFactor;
use Tests\TestCase;

class ExpiredSessionRoutesTest extends TestCase
{
    use InteractsWithRbac, InteractsWithTwoFactor, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_expired_session_token_is_rejected_on_audit_logs(): void
    {
        $user = $this->userWithRole('learner');

        $token = $this->postJson('/api/v1/auth/login', [
            'identifier' => $user->email,
            'password' => self::PASSWORD,
        ])->assertOk()->json('access_token');

        $user->sessions()->update(['expires_at' => now()->subMinute()]);

        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->getJson('/api/v1/admin/audit-logs')
            ->assertStatus(401);
    }
}
