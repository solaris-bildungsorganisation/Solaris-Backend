<?php

namespace Tests\Feature\Api\V1\Me;

use App\Models\User;
use App\Models\UserSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class SessionEndpointsTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    private const BASE = '/api/v1/me/sessions';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    private function allowedUser(): User
    {
        return $this->userWithRole('learner');
    }

    public function test_index_lists_only_my_sessions(): void
    {
        $user = $this->allowedUser();
        $other = $this->allowedUser();
        $this->loginAs($other);
        $token = $this->loginAs($user);

        $this->withToken($token)->getJson(self::BASE)
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_index_denied_without_token(): void
    {
        $this->getJson(self::BASE)->assertUnauthorized();
    }

    public function test_destroy_my_session_allowed(): void
    {
        $user = $this->allowedUser();
        $this->loginAs($user);
        $token = $this->loginAs($user);
        $session = UserSession::where('user_id', $user->id)->first();

        $this->withToken($token)
            ->deleteJson(self::BASE.'/'.$session->id)
            ->assertNoContent();
    }

    public function test_destroy_other_users_session_returns_404(): void
    {
        $user = $this->allowedUser();
        $other = $this->allowedUser();
        $this->loginAs($other);
        $token = $this->loginAs($user);
        $otherSession = UserSession::where('user_id', $other->id)->first();

        $this->withToken($token)
            ->deleteJson(self::BASE.'/'.$otherSession->id)
            ->assertNotFound();
    }

    public function test_destroy_others_keeps_current_session(): void
    {
        $user = $this->allowedUser();
        $this->loginAs($user);
        $this->loginAs($user);
        $token = $this->loginAs($user);

        $this->withToken($token)->deleteJson(self::BASE.'/others')
            ->assertNoContent();

        $this->withToken($token)->getJson(self::BASE)
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_destroy_denied_without_token(): void
    {
        $this->deleteJson(self::BASE.'/others')->assertUnauthorized();
    }
}
