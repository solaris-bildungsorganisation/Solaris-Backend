<?php

namespace Tests\Feature\Api\V1\Me;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Services\SessionService;
use Illuminate\Http\Request;
class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_view_own_profile(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('profile-test');

        app(SessionService::class)->start(
            $user,
            $token,
            Request::create('/api/v1/me', 'GET')
        );

        $response = $this->withToken($token->plainTextToken)
            ->getJson('/api/v1/me');
        $response = $this->withToken($user->createToken('profile-test')->plainTextToken)
            ->getJson('/api/v1/me');

        $response->assertOk();
    }

    public function test_authenticated_user_can_update_own_profile(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('profile-test');

        app(SessionService::class)->start(
            $user,
            $token,
            Request::create('/api/v1/me', 'PATCH')
        );

        $response = $this->withToken($token->plainTextToken)
            ->getJson('/api/v1/me');
        $response = $this->withToken($user->createToken('profile-test')->plainTextToken)
            ->patchJson('/api/v1/me', [
                'first_name' => 'Updated',
                'last_name' => 'User',
                'display_name' => 'Updated User',
            ]);

        $response->assertOk();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'first_name' => 'Updated',
            'last_name' => 'User',
        ]);
    }

    public function test_guest_cannot_view_profile(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_guest_cannot_update_profile(): void
    {
        $this->patchJson('/api/v1/me', [
            'first_name' => 'Updated',
        ])->assertUnauthorized();
    }
}
