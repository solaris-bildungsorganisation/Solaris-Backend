<?php

namespace Tests\Feature\Api\V1\Me;

use App\Models\AccessScope;
use App\Models\User;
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
            ->assertUnprocessable();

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
}
