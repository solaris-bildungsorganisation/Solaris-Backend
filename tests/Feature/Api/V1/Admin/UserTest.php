<?php

namespace Tests\Feature\Api\V1\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Concerns\InteractsWithRbac;
class UserTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithRbac;
    public function test_guest_cannot_access_user_management_endpoints(): void
    {
        $this->getJson('/api/v1/admin/users')->assertUnauthorized();

        $this->postJson('/api/v1/admin/users')->assertUnauthorized();

        $this->getJson('/api/v1/admin/users/1')->assertUnauthorized();

        $this->putJson('/api/v1/admin/users/1')->assertUnauthorized();

        $this->patchJson('/api/v1/admin/users/1/status')->assertUnauthorized();

        $this->postJson('/api/v1/admin/users/1/restore')->assertUnauthorized();
    }
    public function test_platform_admin_can_list_users(): void
    {
        $this->seedRbac();

        $admin = $this->userWithRole('platform_admin');
        $token = $this->loginAs(
            $admin,
            $this->globalScope(),
            'administration'
        );

        $response = $this->withToken($token)
            ->getJson('/api/v1/admin/users');

        $response->assertOk();
    }
    public function test_platform_admin_can_create_user(): void
    {
        $this->seedRbac();

        $admin = $this->userWithRole('platform_admin');
        $token = $this->loginAs(
            $admin,
            $this->globalScope(),
            'administration'
        );

        $response = $this->withToken($token)->postJson('/api/v1/admin/users', [
            'first_name' => 'Test',
            'last_name' => 'User',
            'display_name' => 'Test User',
            'email' => 'close04-test@example.com',
            'password' => 'TestPassword123!',
            'password_confirmation' => 'TestPassword123!',
        ]);

        $response->assertCreated();
        $this->assertDatabaseHas('users', [
            'email' => 'close04-test@example.com',
        ]);
    }
    public function test_platform_admin_can_update_user(): void
    {
        $this->seedRbac();

        $admin = $this->userWithRole('platform_admin');
        $token = $this->loginAs(
            $admin,
            $this->globalScope(),
            'administration'
        );

        $user = \App\Models\User::factory()->create([
            'first_name' => 'Old',
            'last_name' => 'Name',
        ]);

        $response = $this->withToken($token)->putJson(
            "/api/v1/admin/users/{$user->uuid}",
            [
                'first_name' => 'New',
                'last_name' => 'Name',
            ]
        );

        $response->assertOk();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'first_name' => 'New',
        ]);
    }
    public function test_platform_admin_can_update_user_status(): void
    {
        $this->seedRbac();

        $admin = $this->userWithRole('platform_admin');
        $token = $this->loginAs($admin, $this->globalScope(), 'administration');

        $user = \App\Models\User::factory()->create([
            'status' => 'active',
        ]);

        $response = $this->withToken($token)->patchJson(
            "/api/v1/admin/users/{$user->uuid}/status",
            [
                'status' => 'suspended',
                'reason' => 'Administrative review',
            ]
        );

        $response->assertOk();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'status' => 'suspended',
        ]);
    }
    public function test_platform_admin_can_restore_user(): void
    {
        $this->seedRbac();

        $admin = $this->userWithRole('platform_admin');
        $token = $this->loginAs($admin, $this->globalScope(), 'administration');

        $user = \App\Models\User::factory()->create();
        $user->delete();

        $response = $this->withToken($token)->postJson(
            "/api/v1/admin/users/{$user->uuid}/restore"
        );

        $response->assertOk();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'deleted_at' => null,
        ]);
    }
    public function test_platform_admin_can_view_user_details(): void
    {
        $this->seedRbac();

        $admin = $this->userWithRole('platform_admin');
        $token = $this->loginAs($admin, $this->globalScope(), 'administration');

        $user = \App\Models\User::factory()->create();

        $response = $this->withToken($token)->getJson(
            "/api/v1/admin/users/{$user->uuid}"
        );

        $response->assertOk()
            ->assertJsonPath('data.uuid', $user->uuid);
    }
}
