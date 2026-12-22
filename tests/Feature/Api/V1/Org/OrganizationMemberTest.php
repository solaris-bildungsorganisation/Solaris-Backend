<?php

namespace Tests\Feature\Api\V1\Org;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Concerns\InteractsWithRbac;
use App\Models\AccessScope;
use App\Models\User;
class OrganizationMemberTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithRbac;

    public function test_guest_cannot_access_organization_members(): void
    {
        $response = $this->getJson('/api/v1/organizations/1/members');

        $response->assertUnauthorized();
    }
    public function test_organization_admin_can_list_members(): void
    {
        $this->seedRbac();

        $organization = $this->makeOrganization();
        $scope = AccessScope::forOrganization($organization);

        $admin = $this->userWithRole('organization_admin', $scope);

        $token = $this->loginAs($admin, $scope, 'organization');

        $response = $this->withToken($token)->getJson(
            "/api/v1/organizations/{$organization->uuid}/members"
        );

        $response->assertOk();
    }
    public function test_organization_admin_can_update_member(): void
    {
        $this->seedRbac();

        $organization = $this->makeOrganization();
        $scope = AccessScope::forOrganization($organization);

        $admin = $this->userWithRole('organization_admin', $scope);
        $token = $this->loginAs($admin, $scope, 'organization');

        $member = User::factory()->create();
        $membership = $this->addMember($member, $organization);

        $response = $this->withToken($token)->patchJson(
            "/api/v1/organizations/{$organization->uuid}/members/{$membership->id}",
            [
                'membership_type' => 'instructor',
                'title' => 'مدرب برمجة',
            ]
        );

        $response->assertOk();
        $this->assertDatabaseHas('activity_log', [
            'description' => 'Organization membership updated',
            'subject_id' => $membership->id,
        ]);
        $this->assertDatabaseHas('organization_memberships', [
            'id' => $membership->id,
            'membership_type' => 'instructor',
            'title' => 'مدرب برمجة',
        ]);
    }
    public function test_organization_admin_can_remove_member(): void
    {
        $this->seedRbac();

        $organization = $this->makeOrganization();
        $scope = AccessScope::forOrganization($organization);

        $admin = $this->userWithRole('organization_admin', $scope);
        $token = $this->loginAs($admin, $scope, 'organization');

        $member = User::factory()->create();
        $membership = $this->addMember($member, $organization);

        $response = $this->withToken($token)->deleteJson(
            "/api/v1/organizations/{$organization->uuid}/members/{$membership->id}"
        );

        $response->assertOk();
        $this->assertDatabaseHas('activity_log', [
            'description' => 'Organization member removed',
            'subject_id' => $membership->id,
        ]);

        $this->assertDatabaseHas('organization_memberships', [
            'id' => $membership->id,
            'status' => 'removed',
        ]);

    }
    public function test_organization_admin_cannot_remove_last_admin(): void
    {
        $this->seedRbac();

        $organization = $this->makeOrganization();
        $scope = AccessScope::forOrganization($organization);

        $actor = $this->userWithRole('organization_admin', $scope);
        $token = $this->loginAs($actor, $scope, 'organization');

        $lastAdmin = User::factory()->create();
        $membership = $this->addMember($lastAdmin, $organization);

        $this->grantRole($lastAdmin, 'organization_admin', $scope);

        $response = $this->withToken($token)->deleteJson(
            "/api/v1/organizations/{$organization->uuid}/members/{$membership->id}"
        );

        $response->assertStatus(422);

        $this->assertDatabaseHas('organization_memberships', [
            'id' => $membership->id,
            'status' => 'active',
        ]);

    }
    public function test_organization_member_can_leave_organization(): void
    {
        $this->seedRbac();

        $organization = $this->makeOrganization();
        $scope = AccessScope::forOrganization($organization);

        $member = User::factory()->create();
        $membership = $this->addMember($member, $organization);

        $token = $this->loginAs($member, $scope, 'organization');

        $response = $this->withToken($token)->postJson(
            "/api/v1/organizations/{$organization->uuid}/leave"
        );

        $response->assertOk();

        $this->assertDatabaseHas('activity_log', [
            'description' => 'Organization member left',
            'subject_id' => $membership->id,
        ]);
        $this->assertDatabaseHas('organization_memberships', [
            'id' => $membership->id,
            'status' => 'left',
        ]);

    }
    public function test_organization_member_cannot_update_own_membership(): void
    {
        $this->seedRbac();

        $organization = $this->makeOrganization();
        $scope = AccessScope::forOrganization($organization);

        $member = User::factory()->create();
        $membership = $this->addMember($member, $organization);

        $token = $this->loginAs($member, $scope, 'organization');

        $response = $this->withToken($token)->patchJson(
            "/api/v1/organizations/{$organization->uuid}/members/{$membership->id}",
            ['title' => 'تعديل غير مسموح']
        );

        $response->assertForbidden();

        $this->assertDatabaseMissing('organization_memberships', [
            'id' => $membership->id,
            'title' => 'تعديل غير مسموح',
        ]);

    }

    public function test_organization_member_cannot_remove_own_membership(): void
    {
        $this->seedRbac();

        $organization = $this->makeOrganization();
        $scope = AccessScope::forOrganization($organization);

        $member = User::factory()->create();
        $membership = $this->addMember($member, $organization);

        $token = $this->loginAs($member, $scope, 'organization');

        $response = $this->withToken($token)->deleteJson(
            "/api/v1/organizations/{$organization->uuid}/members/{$membership->id}"
        );

        $response->assertForbidden();

        $this->assertDatabaseHas('organization_memberships', [
            'id' => $membership->id,
            'status' => 'active',
        ]);

    }
}
