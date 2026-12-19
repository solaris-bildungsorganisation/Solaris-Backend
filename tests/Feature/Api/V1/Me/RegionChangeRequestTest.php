<?php

namespace Tests\Feature\Api\V1\Me;

use App\Models\AccessScope;
use App\Models\User;
use App\Models\UserRegionChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class RegionChangeRequestTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    public function test_user_can_request_a_region_change_and_admin_can_apply_it(): void
    {
        $oldCountry = $this->makeCountry('AA');
        $oldRegion = $this->makeRegion($oldCountry);
        $newCountry = $this->makeCountry('BB');
        $newRegion = $this->makeRegion($newCountry);
        $user = User::factory()->create([
            'country_id' => $oldCountry->id,
            'region_id' => $oldRegion->id,
        ]);
        $this->grantRole($user, 'learner');
        $token = $this->loginAs($user, null, 'learning');
        $payload = [
            'new_country_id' => $newCountry->id,
            'new_region_id' => $newRegion->id,
            'reason' => 'انتقلت إلى منطقة أخرى',
        ];

        $response = $this->withToken($token)->postJson('/api/v1/me/region-change-requests', $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending');
        $uuid = $response->json('data.uuid');

        $this->withToken($token)->getJson('/api/v1/me/region-change-requests')
            ->assertOk()
            ->assertJsonPath('data.0.uuid', $uuid)
            ->assertJsonPath('data.0.old_region_id', $oldRegion->id)
            ->assertJsonPath('data.0.new_region_id', $newRegion->id);

        $this->withToken($token)->postJson('/api/v1/me/region-change-requests', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('region_change');

        $admin = User::factory()->create();
        $scope = AccessScope::forCountry($newCountry);
        $this->grantRole($admin, 'platform_admin', $scope);
        $adminToken = $this->loginAs($admin, $scope, 'administration');

        $this->withToken($adminToken)->getJson("/api/v1/admin/region-change-requests?status=pending&country_id={$newCountry->id}")
            ->assertOk()
            ->assertJsonPath('data.0.uuid', $uuid);
        $this->withToken($adminToken)->patchJson("/api/v1/admin/region-change-requests/{$uuid}", [
            'decision' => 'approve',
        ])->assertOk()->assertJsonPath('data.status', 'applied');

        $this->grantRole($user, 'platform_admin', $scope);
        $selfReviewToken = $this->loginAs($user, $scope, 'administration');
        $this->withToken($selfReviewToken)->patchJson("/api/v1/admin/region-change-requests/{$uuid}", [
            'decision' => 'approve',
        ])->assertForbidden();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'country_id' => $newCountry->id,
            'region_id' => $newRegion->id,
        ]);
        $this->assertDatabaseHas('user_region_changes', [
            'uuid' => $uuid,
            'status' => 'applied',
            'requested_by' => $user->id,
            'reviewed_by' => $admin->id,
        ]);
        $changeId = DB::table('user_region_changes')->where('uuid', $uuid)->value('id');
        $this->assertDatabaseHas('activity_log', [
            'subject_type' => UserRegionChange::class,
            'subject_id' => $changeId,
            'event' => 'region_change.requested',
            'causer_id' => $user->id,
        ]);
        $this->assertDatabaseHas('activity_log', [
            'subject_type' => UserRegionChange::class,
            'subject_id' => $changeId,
            'event' => 'region_change.applied',
            'causer_id' => $admin->id,
        ]);
    }

    public function test_creation_rejects_mismatched_region_and_rejection_requires_notes(): void
    {
        $country = $this->makeCountry('CC');
        $region = $this->makeRegion($country);
        $otherCountry = $this->makeCountry('DD');
        $otherRegion = $this->makeRegion($otherCountry);
        $user = User::factory()->create([
            'country_id' => $country->id,
            'region_id' => $region->id,
        ]);
        $this->grantRole($user, 'learner');
        $token = $this->loginAs($user, null, 'learning');

        $this->withToken($token)->postJson('/api/v1/me/region-change-requests', [
            'new_country_id' => $country->id,
            'new_region_id' => $otherRegion->id,
            'reason' => 'سبب',
        ])->assertUnprocessable()->assertJsonValidationErrors('new_region_id');

        $this->withToken($token)->postJson('/api/v1/me/region-change-requests', [
            'new_country_id' => $otherCountry->id,
            'new_region_id' => $otherRegion->id,
            'reason' => 'سبب',
        ])->assertCreated();

        $admin = User::factory()->create();
        $scope = AccessScope::forCountry($country);
        $this->grantRole($admin, 'platform_admin', $scope);
        $adminToken = $this->loginAs($admin, $scope, 'administration');
        $change = $user->regionChanges()->firstOrFail();

        $this->withToken($adminToken)->patchJson("/api/v1/admin/region-change-requests/{$change->uuid}", [
            'decision' => 'reject',
        ])->assertUnprocessable()->assertJsonValidationErrors('notes');

        $this->withToken($adminToken)->patchJson("/api/v1/admin/region-change-requests/{$change->uuid}", [
            'decision' => 'reject',
            'notes' => 'المستندات غير مكتملة',
        ])->assertOk()->assertJsonPath('data.status', 'rejected');

        $this->assertDatabaseHas('activity_log', [
            'subject_id' => $change->id,
            'event' => 'region_change.rejected',
        ]);
        $activity = DB::table('activity_log')->where('subject_id', $change->id)
            ->where('event', 'region_change.rejected')->first();
        $this->assertSame(
            'المستندات غير مكتملة',
            json_decode($activity->properties, true)['after']['notes'],
        );
    }

    public function test_admin_outside_both_regions_cannot_view_or_review_request(): void
    {
        $oldCountry = $this->makeCountry('EE');
        $oldRegion = $this->makeRegion($oldCountry);
        $newCountry = $this->makeCountry('FF');
        $newRegion = $this->makeRegion($newCountry);
        $outsideCountry = $this->makeCountry('GG');
        $user = User::factory()->create([
            'country_id' => $oldCountry->id,
            'region_id' => $oldRegion->id,
        ]);
        $this->grantRole($user, 'learner');
        $userToken = $this->loginAs($user, null, 'learning');

        $response = $this->withToken($userToken)->postJson('/api/v1/me/region-change-requests', [
            'new_country_id' => $newCountry->id,
            'new_region_id' => $newRegion->id,
            'reason' => 'انتقلت إلى منطقة أخرى',
        ])->assertCreated();
        $uuid = $response->json('data.uuid');

        $admin = User::factory()->create();
        $outsideScope = AccessScope::forCountry($outsideCountry);
        $this->grantRole($admin, 'platform_admin', $outsideScope);
        $adminToken = $this->loginAs($admin, $outsideScope, 'administration');

        $this->withToken($adminToken)->getJson("/api/v1/admin/region-change-requests/{$uuid}")
            ->assertNotFound();
        $this->withToken($adminToken)->patchJson("/api/v1/admin/region-change-requests/{$uuid}", [
            'decision' => 'approve',
        ])->assertNotFound();

        $this->assertDatabaseHas('user_region_changes', [
            'uuid' => $uuid,
            'status' => 'pending',
        ]);
    }

    public function test_user_only_sees_their_own_region_change_requests(): void
    {
        $firstCountry = $this->makeCountry('HH');
        $firstRegion = $this->makeRegion($firstCountry);
        $secondCountry = $this->makeCountry('II');
        $secondRegion = $this->makeRegion($secondCountry);
        $thirdCountry = $this->makeCountry('JJ');
        $thirdRegion = $this->makeRegion($thirdCountry);

        $firstUser = User::factory()->create([
            'country_id' => $firstCountry->id,
            'region_id' => $firstRegion->id,
        ]);
        $secondUser = User::factory()->create([
            'country_id' => $secondCountry->id,
            'region_id' => $secondRegion->id,
        ]);
        $this->grantRole($firstUser, 'learner');
        $this->grantRole($secondUser, 'learner');

        $firstToken = $this->loginAs($firstUser, null, 'learning');
        $firstUuid = $this->withToken($firstToken)->postJson('/api/v1/me/region-change-requests', [
            'new_country_id' => $secondCountry->id,
            'new_region_id' => $secondRegion->id,
            'reason' => 'طلب المستخدم الأول',
        ])->assertCreated()->json('data.uuid');

        $secondToken = $this->loginAs($secondUser, null, 'learning');
        $secondUuid = $this->withToken($secondToken)->postJson('/api/v1/me/region-change-requests', [
            'new_country_id' => $thirdCountry->id,
            'new_region_id' => $thirdRegion->id,
            'reason' => 'طلب المستخدم الثاني',
        ])->assertCreated()->json('data.uuid');

        $this->app['auth']->forgetGuards();
        $this->withToken($firstToken)->getJson('/api/v1/me/region-change-requests')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.uuid', $firstUuid)
            ->assertJsonMissing(['uuid' => $secondUuid]);
        $this->app['auth']->forgetGuards();
        $this->withToken($secondToken)->getJson('/api/v1/me/region-change-requests')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.uuid', $secondUuid)
            ->assertJsonMissing(['uuid' => $firstUuid]);
    }

    public function test_each_region_change_endpoint_allows_authorized_users_and_denies_others(): void
    {
        $oldCountry = $this->makeCountry('KK');
        $oldRegion = $this->makeRegion($oldCountry);
        $newCountry = $this->makeCountry('LL');
        $newRegion = $this->makeRegion($newCountry);

        $requester = User::factory()->create([
            'country_id' => $oldCountry->id,
            'region_id' => $oldRegion->id,
        ]);
        $this->grantRole($requester, 'learner');
        $requesterToken = $this->loginAs($requester, null, 'learning');
        $payload = [
            'new_country_id' => $newCountry->id,
            'new_region_id' => $newRegion->id,
            'reason' => 'انتقلت إلى منطقة أخرى',
        ];

        $created = $this->withToken($requesterToken)
            ->postJson('/api/v1/me/region-change-requests', $payload)
            ->assertCreated();
        $uuid = $created->json('data.uuid');

        $admin = User::factory()->create();
        $scope = AccessScope::forCountry($newCountry);
        $this->grantRole($admin, 'platform_admin', $scope);
        $adminToken = $this->loginAs($admin, $scope, 'administration');

        $withoutPermissions = User::factory()->create();
        $withoutPermissionsToken = $this->loginAs($withoutPermissions);

        $this->app['auth']->forgetGuards();
        $this->withToken($withoutPermissionsToken)
            ->postJson('/api/v1/me/region-change-requests', $payload)
            ->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withToken($requesterToken)
            ->getJson('/api/v1/me/region-change-requests')
            ->assertOk()
            ->assertJsonPath('data.0.uuid', $uuid);
        $this->app['auth']->forgetGuards();
        $this->withToken($withoutPermissionsToken)
            ->getJson('/api/v1/me/region-change-requests')
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/region-change-requests')
            ->assertOk()
            ->assertJsonPath('data.0.uuid', $uuid);
        $this->app['auth']->forgetGuards();
        $this->withToken($withoutPermissionsToken)
            ->getJson('/api/v1/admin/region-change-requests')
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/region-change-requests/{$uuid}")
            ->assertOk()
            ->assertJsonPath('data.uuid', $uuid);
        $this->app['auth']->forgetGuards();
        $this->withToken($withoutPermissionsToken)
            ->getJson("/api/v1/admin/region-change-requests/{$uuid}")
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withToken($withoutPermissionsToken)
            ->patchJson("/api/v1/admin/region-change-requests/{$uuid}", [
                'decision' => 'reject',
                'notes' => 'لا توجد صلاحية',
            ])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/region-change-requests/{$uuid}", [
                'decision' => 'reject',
                'notes' => 'المستندات غير مكتملة',
            ])->assertOk()
            ->assertJsonPath('data.status', 'rejected');
    }

    public function test_creation_rejects_the_users_current_location(): void
    {
        $country = $this->makeCountry('MM');
        $region = $this->makeRegion($country);
        $user = User::factory()->create([
            'country_id' => $country->id,
            'region_id' => $region->id,
        ]);
        $this->grantRole($user, 'learner');
        $token = $this->loginAs($user, null, 'learning');

        $this->withToken($token)->postJson('/api/v1/me/region-change-requests', [
            'new_country_id' => $country->id,
            'new_region_id' => $region->id,
            'reason' => 'No location change',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('new_region_id');

        $this->assertDatabaseCount('user_region_changes', 0);
    }

    public function test_already_reviewed_request_cannot_be_reviewed_again(): void
    {
        $oldCountry = $this->makeCountry('NN');
        $oldRegion = $this->makeRegion($oldCountry);
        $newCountry = $this->makeCountry('OO');
        $newRegion = $this->makeRegion($newCountry);
        $requester = User::factory()->create([
            'country_id' => $oldCountry->id,
            'region_id' => $oldRegion->id,
        ]);
        $this->grantRole($requester, 'learner');
        $requesterToken = $this->loginAs($requester, null, 'learning');

        $request = $this->withToken($requesterToken)
            ->postJson('/api/v1/me/region-change-requests', [
                'new_country_id' => $newCountry->id,
                'new_region_id' => $newRegion->id,
                'reason' => 'Move to another region',
            ])->assertCreated();

        $reviewer = User::factory()->create();
        $scope = AccessScope::forCountry($newCountry);
        $this->grantRole($reviewer, 'platform_admin', $scope);
        $reviewerToken = $this->loginAs($reviewer, $scope, 'administration');
        $requestUrl = "/api/v1/admin/region-change-requests/{$request->json('data.uuid')}";

        $this->withToken($reviewerToken)->patchJson($requestUrl, [
            'decision' => 'approve',
        ])->assertOk()->assertJsonPath('data.status', 'applied');

        $this->app['auth']->forgetGuards();
        $this->withToken($reviewerToken)->patchJson($requestUrl, [
            'decision' => 'reject',
            'notes' => 'A second decision',
        ])->assertUnprocessable()->assertJsonValidationErrors('decision');
    }

    public function test_approval_is_rejected_if_requesters_location_changed_after_submission(): void
    {
        $oldCountry = $this->makeCountry('PP');
        $oldRegion = $this->makeRegion($oldCountry);
        $newCountry = $this->makeCountry('QQ');
        $newRegion = $this->makeRegion($newCountry);
        $otherCountry = $this->makeCountry('RR');
        $otherRegion = $this->makeRegion($otherCountry);
        $requester = User::factory()->create([
            'country_id' => $oldCountry->id,
            'region_id' => $oldRegion->id,
        ]);
        $this->grantRole($requester, 'learner');
        $requesterToken = $this->loginAs($requester, null, 'learning');

        $request = $this->withToken($requesterToken)
            ->postJson('/api/v1/me/region-change-requests', [
                'new_country_id' => $newCountry->id,
                'new_region_id' => $newRegion->id,
                'reason' => 'Move to another region',
            ])->assertCreated();
        $requestUuid = $request->json('data.uuid');

        $requester->forceFill([
            'country_id' => $otherCountry->id,
            'region_id' => $otherRegion->id,
        ])->save();

        $reviewer = User::factory()->create();
        $scope = AccessScope::forCountry($newCountry);
        $this->grantRole($reviewer, 'platform_admin', $scope);
        $reviewerToken = $this->loginAs($reviewer, $scope, 'administration');

        $this->withToken($reviewerToken)
            ->patchJson("/api/v1/admin/region-change-requests/{$requestUuid}", [
                'decision' => 'approve',
            ])->assertUnprocessable()->assertJsonValidationErrors('request');

        $this->assertDatabaseHas('user_region_changes', [
            'uuid' => $requestUuid,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $requester->id,
            'country_id' => $otherCountry->id,
            'region_id' => $otherRegion->id,
        ]);
    }

    public function test_approval_is_rejected_if_target_region_no_longer_matches_country(): void
    {
        $oldCountry = $this->makeCountry('SS');
        $oldRegion = $this->makeRegion($oldCountry);
        $newCountry = $this->makeCountry('TT');
        $newRegion = $this->makeRegion($newCountry);
        $otherCountry = $this->makeCountry('UU');
        $requester = User::factory()->create([
            'country_id' => $oldCountry->id,
            'region_id' => $oldRegion->id,
        ]);
        $this->grantRole($requester, 'learner');
        $requesterToken = $this->loginAs($requester, null, 'learning');

        $request = $this->withToken($requesterToken)
            ->postJson('/api/v1/me/region-change-requests', [
                'new_country_id' => $newCountry->id,
                'new_region_id' => $newRegion->id,
                'reason' => 'Move to another region',
            ])->assertCreated();
        $requestUuid = $request->json('data.uuid');

        DB::table('user_region_changes')
            ->where('uuid', $requestUuid)
            ->update(['new_country_id' => $otherCountry->id]);

        $reviewer = User::factory()->create();
        $scope = AccessScope::forCountry($oldCountry);
        $this->grantRole($reviewer, 'platform_admin', $scope);
        $reviewerToken = $this->loginAs($reviewer, $scope, 'administration');

        $this->withToken($reviewerToken)
            ->patchJson("/api/v1/admin/region-change-requests/{$requestUuid}", [
                'decision' => 'approve',
            ])->assertUnprocessable()->assertJsonValidationErrors('request');

        $this->assertDatabaseHas('user_region_changes', [
            'uuid' => $requestUuid,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $requester->id,
            'country_id' => $oldCountry->id,
            'region_id' => $oldRegion->id,
        ]);
    }
}
