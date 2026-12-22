<?php

namespace Tests\Feature\Api\V1\Org;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;
use App\Models\OrganizationInvitation;
use App\Services\Notifications\NotificationService;
use Mockery;
use App\Models\User;
use App\Models\OrganizationMembership;
class OrganizationInvitationTest extends TestCase
{
    use InteractsWithRbac;
    use RefreshDatabase;public function test_organization_admin_can_create_and_audit_invitation(): void
{
    $this->seedRbac();

    $organization = $this->makeOrganization();
    $scope = \App\Models\AccessScope::forOrganization($organization);

    $admin = $this->userWithRole('organization_admin', $scope);
    $token = $this->loginAs($admin, $scope, 'organization');

    $this->mock(NotificationService::class, function ($mock) {
        $mock->shouldReceive('send')->once()->andReturn('test-notification-uuid');
    });
    User::factory()->create([
        'email' => 'invite-close04@example.com',
    ]);
    $response = $this->withToken($token)->postJson(
        "/api/v1/organizations/{$organization->uuid}/invitations",
        [
            'email' => 'invite-close04@example.com',
            'membership_type' => 'member',
        ]
    );

    $response->assertCreated();

    $this->assertDatabaseHas('organization_invitations', [
        'organization_id' => $organization->id,
        'email' => 'invite-close04@example.com',
        'status' => 'pending',
        'invited_by' => $admin->id,
    ]);

    $this->assertDatabaseHas('activity_log', [
        'description' => 'Organization invitation created',
        'causer_id' => $admin->id,
    ]);
}
    public function test_organization_admin_can_revoke_and_audit_invitation(): void
    {
        $this->seedRbac();

        $organization = $this->makeOrganization();
        $scope = \App\Models\AccessScope::forOrganization($organization);

        $admin = $this->userWithRole('organization_admin', $scope);
        $token = $this->loginAs($admin, $scope, 'organization');

        $invitation = OrganizationInvitation::create([
            'organization_id' => $organization->id,
            'email' => 'revoke-close04@example.com',
            'membership_type' => 'member',
            'token_hash' => hash('sha256', 'close04-test-token'),
            'invited_by' => $admin->id,
            'expires_at' => now()->addDays(7),
        ]);

        $response = $this->withToken($token)->deleteJson(
            "/api/v1/organizations/{$organization->uuid}/invitations/{$invitation->id}"
        );

        $response->assertOk();

        $this->assertDatabaseHas('organization_invitations', [
            'id' => $invitation->id,
            'status' => 'revoked',
        ]);

        $this->assertDatabaseHas('activity_log', [
            'description' => 'Organization invitation revoked',
            'causer_id' => $admin->id,
        ]);
    }
    public function test_existing_user_can_accept_organization_invitation(): void
    {
        $this->seedRbac();
        $organization = $this->makeOrganization();
        $scope = \App\Models\AccessScope::forOrganization($organization);

        $admin = $this->userWithRole('organization_admin', $scope);
        $recipient = User::factory()->create([
            'email' => 'accept-close04@example.com',
        ]);

        $role = \App\Models\Role::query()
            ->where('name', 'academic_student')
            ->firstOrFail();

        $plainToken = str_repeat('a', 64);

        $invitation = OrganizationInvitation::create([
            'organization_id' => $organization->id,
            'email' => $recipient->email,
            'role_id' => $role->id,
            'membership_type' => 'member',
            'token_hash' => hash('sha256', $plainToken),
            'invited_by' => $admin->id,
            'expires_at' => now()->addDays(7),
        ]);

        $recipientToken = $this->loginAs($recipient, $scope, 'organization');

        $response = $this->withToken($recipientToken)->postJson('/api/v1/invitations/accept', [
            'token' => $plainToken,
        ]);

        $response->assertOk();

        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $organization->id,
            'user_id' => $recipient->id,
            'status' => 'active',
        ]);

        $this->assertDatabaseHas('organization_invitations', [
            'id' => $invitation->id,
            'status' => 'accepted',
            'accepted_by' => $recipient->id,
        ]);

        $this->assertDatabaseHas('activity_log', [
            'description' => 'Organization invitation accepted',
            'causer_id' => $recipient->id,
        ]);
    }

    public function test_guest_cannot_accept_organization_invitation(): void
    {
        $response = $this->postJson('/api/v1/invitations/accept', [
            'token' => str_repeat('a', 64),
        ]);

        $response->assertUnauthorized();
    }
    public function test_expired_invitation_cannot_be_accepted(): void
    {
        $this->seedRbac();

        $organization = $this->makeOrganization();
        $recipient = User::factory()->create([
            'email' => 'expired-close04@example.com',
        ]);
        $admin = User::factory()->create();

        $plainToken = str_repeat('b', 64);

        OrganizationInvitation::create([
            'organization_id' => $organization->id,
            'email' => $recipient->email,
            'membership_type' => 'member',
            'token_hash' => hash('sha256', $plainToken),
            'invited_by' => $admin->id,
            'expires_at' => now()->subDay(),
        ]);

        $scope = \App\Models\AccessScope::forOrganization($organization);
        $recipientToken = $this->loginAs($recipient, $scope, 'organization');

        $response = $this->withToken($recipientToken)->postJson(
            '/api/v1/invitations/accept',
            ['token' => $plainToken]
        );

        $response->assertStatus(410);
    }
    public function test_user_cannot_accept_invitation_for_another_email(): void
    {
        $this->seedRbac();

        $organization = $this->makeOrganization();

        $admin = User::factory()->create();

        $recipient = User::factory()->create([
            'email' => 'different-close04@example.com',
        ]);

        $plainToken = str_repeat('c', 64);

        OrganizationInvitation::create([
            'organization_id' => $organization->id,
            'email' => 'invited-close04@example.com',
            'membership_type' => 'member',
            'token_hash' => hash('sha256', $plainToken),
            'invited_by' => $admin->id,
            'expires_at' => now()->addDays(7),
        ]);

        $scope = \App\Models\AccessScope::forOrganization($organization);
        $recipientToken = $this->loginAs($recipient, $scope, 'organization');

        $response = $this->withToken($recipientToken)->postJson(
            '/api/v1/invitations/accept',
            ['token' => $plainToken]
        );

        $response->assertStatus(422);
    }

    public function test_invitation_cannot_be_accepted_twice(): void
    {
        $this->seedRbac();

        $organization = $this->makeOrganization();
        $admin = User::factory()->create();

        $recipient = User::factory()->create([
            'email' => 'twice-close04@example.com',
        ]);

        $plainToken = str_repeat('d', 64);

        OrganizationInvitation::create([
            'organization_id' => $organization->id,
            'email' => $recipient->email,
            'membership_type' => 'member',
            'token_hash' => hash('sha256', $plainToken),
            'invited_by' => $admin->id,
            'expires_at' => now()->addDays(7),
        ]);

        $scope = \App\Models\AccessScope::forOrganization($organization);
        $recipientToken = $this->loginAs($recipient, $scope, 'organization');

        $url = '/api/v1/invitations/accept';

        $firstResponse = $this->withToken($recipientToken)->postJson($url, [
            'token' => $plainToken,
        ]);

        $firstResponse->assertOk();

        $secondResponse = $this->withToken($recipientToken)->postJson($url, [
            'token' => $plainToken,
        ]);

        $secondResponse->assertStatus(422);
    }
}
