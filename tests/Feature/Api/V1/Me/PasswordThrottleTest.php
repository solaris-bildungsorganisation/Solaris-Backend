<?php

namespace Tests\Feature\Api\V1\Me;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PasswordThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_change_is_throttled_after_repeated_wrong_attempts(): void
    {
        $user = User::factory()->create([
            'password' => bcrypt('correct-password-123'),
            'status' => 'active',
        ]);

        Sanctum::actingAs($user);

        for ($i = 0; $i < 5; $i++) {
            $this->putJson('/api/v1/me/password', [
                'current_password' => 'wrong-password',
                'password' => 'NewStrongPassword-456',
                'password_confirmation' => 'NewStrongPassword-456',
            ])->assertStatus(422);
        }

        $this->putJson('/api/v1/me/password', [
            'current_password' => 'wrong-password',
            'password' => 'NewStrongPassword-456',
            'password_confirmation' => 'NewStrongPassword-456',
        ])->assertStatus(429);
    }

    public function test_failed_password_change_attempt_is_logged(): void
    {
        $user = User::factory()->create([
            'password' => bcrypt('correct-password-123'),
            'status' => 'active',
        ]);

        Sanctum::actingAs($user);

        $this->putJson('/api/v1/me/password', [
            'current_password' => 'wrong-password',
            'password' => 'NewStrongPassword-456',
            'password_confirmation' => 'NewStrongPassword-456',
        ])->assertStatus(422);

        $this->assertDatabaseHas('auth_events', [
            'user_id' => $user->getKey(),
            'event' => 'password_change_failed',
        ]);
    }
}
