<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApiJsonErrorsTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_api_request_without_accept_header_returns_401_json(): void
    {
        $response = $this->withoutHeader('Accept')
            ->get('/api/v1/me/scopes');

        $response->assertStatus(401)
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message']);
    }

    public function test_unauthorized_api_request_without_accept_header_returns_403_json(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->withoutHeader('Accept')
            ->get('/api/v1/admin/notification-types');

        $response->assertStatus(403)
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message']);
    }
}
