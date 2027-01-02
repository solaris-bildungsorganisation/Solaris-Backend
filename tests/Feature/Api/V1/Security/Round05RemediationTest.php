<?php

namespace Tests\Feature\Api\V1\Security;

use App\Jobs\IssuePasswordResetCode;
use App\Models\AccessScope;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\RegionAccessPolicy;
use App\Models\ReportExport;
use App\Models\SuccessStory;
use App\Models\User;
use App\Models\UserSession;
use App\Models\VerificationCode;
use App\Services\VerificationCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

/** اختبارات انحدار لإصلاحات الجولة 05 (R05-xx) والثغرات الجديدة (N-x). */
class Round05RemediationTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedRbac();
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushAccess();

        return $this->withToken($token);
    }

    // ───────────── R05-04 ─────────────

    public function test_r05_04_new_reset_code_revokes_previous_ones(): void
    {
        $user = User::factory()->create();
        $service = app(VerificationCodeService::class);

        $old = $service->issue('email', $user->email, $user->id);
        $new = $service->issue('email', $user->email, $user->id);

        $this->assertFalse($service->verify($old['verificationCode'], $old['code']));
        $this->assertSame(1, VerificationCode::query()->where('user_id', $user->id)->usable()->count());
        $this->assertTrue($service->verify($new['verificationCode'], $new['code']));
    }

    public function test_r05_04_identifier_limit_survives_ip_rotation_and_spelling_variants(): void
    {
        config(['solaris.rate_limits.code_per_minute' => 3]);

        foreach (['victim@example.test', 'VICTIM@example.test', 'víctim@example.test'] as $i => $identifier) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])
                ->postJson('/api/v1/auth/password/forgot', ['identifier' => $identifier])
                ->assertStatus(202);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])
            ->postJson('/api/v1/auth/password/forgot', ['identifier' => 'victim@example.test'])
            ->assertStatus(429);
    }

    // ───────────── N-8 ─────────────

    public function test_n8_forgot_password_does_the_same_work_for_known_and_unknown_accounts(): void
    {
        Queue::fake();
        $user = User::factory()->create();

        foreach ([$user->email, 'nobody@example.test'] as $identifier) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->postJson('/api/v1/auth/password/forgot', ['identifier' => $identifier])->assertStatus(202);
            $this->assertSame([], DB::getQueryLog(), 'the request itself must not look the account up');
        }

        Queue::assertPushed(IssuePasswordResetCode::class, 2);
        $this->assertSame(0, VerificationCode::query()->count());
    }

    public function test_n8_forgot_password_keeps_the_same_answer_when_the_queue_is_down(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.table' => 'missing_jobs_table']);

        $this->postJson('/api/v1/auth/password/forgot', ['identifier' => 'nobody@example.test'])->assertStatus(202);
    }

    // ───────────── R05-06 ─────────────

    public function test_r05_06_expired_session_is_rejected_on_dashboard_and_broadcasting(): void
    {
        $admin = $this->userWithRole('platform_admin');

        $this->as($this->loginAs($admin))->getJson('/api/v1/admin/dashboard')->assertOk();

        foreach ([['GET', '/api/v1/admin/dashboard'], ['POST', '/broadcasting/auth']] as [$method, $uri]) {
            $token = $this->loginAs($admin);
            UserSession::query()->where('personal_access_token_id', (int) explode('|', $token)[0])
                ->update(['expires_at' => now()->subMinute()]);

            $this->as($token)->json($method, $uri, [
                'channel_name' => 'private-users.'.$admin->uuid,
                'socket_id' => '1.1',
            ])->assertUnauthorized();
        }
    }

    // ───────────── R05-03 · N-2 ─────────────

    public function test_r05_03_archived_organization_cannot_be_verified(): void
    {
        $token = $this->loginAs($this->userWithRole('platform_admin'));
        $archived = $this->makeOrganization(status: 'archived');
        $pending = $this->makeOrganization(status: 'pending');

        $this->as($token)->postJson("/api/v1/admin/organizations/{$archived->uuid}/verify")->assertUnprocessable();
        $this->assertNull($archived->fresh()->verified_at);

        $this->as($token)->postJson("/api/v1/admin/organizations/{$pending->uuid}/verify")->assertOk();
        $this->assertNotNull($pending->fresh()->verified_at);
    }

    public function test_n2_authorized_admin_can_change_organization_status_within_scope_only(): void
    {
        $country = $this->makeCountry('AA');
        $scope = AccessScope::forCountry($country);
        $inside = $this->makeOrganization($country);
        $outside = $this->makeOrganization($this->makeCountry('BB'));
        $token = $this->loginAs($this->userWithRole('platform_admin', $scope), $scope, 'administration');
        $payload = ['status' => 'suspended', 'reason' => 'test'];

        $this->as($token)->patchJson("/api/v1/admin/organizations/{$inside->uuid}/status", $payload)->assertOk();
        $this->assertSame('suspended', $inside->fresh()->status);

        $this->as($token)->patchJson("/api/v1/admin/organizations/{$outside->uuid}/status", $payload)->assertNotFound();
        $this->assertSame('active', $outside->fresh()->status);
    }    // ───────────── N-5 · N-6 ─────────────

    public function test_close05_viewing_organization_outside_scope_returns_404(): void
    {
        $country = $this->makeCountry('AA');
        $scope = AccessScope::forCountry($country);

        $inside = $this->makeOrganization($country);
        $outside = $this->makeOrganization($this->makeCountry('BB'));

        $token = $this->loginAs(
            $this->userWithRole('platform_admin', $scope),
            $scope,
            'administration'
        );

        $this->as($token)
            ->getJson('/api/v1/organizations/'.$inside->uuid)
            ->assertOk();

        $this->as($token)
            ->getJson('/api/v1/organizations/'.$outside->uuid)
            ->assertNotFound();
    }

    public function test_n5_suspended_member_loses_organization_roles_until_reactivated(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        [$org, $scope, $adminToken] = $this->organizationWithAdmin();
        $member = $this->userWithRole('organization_admin', $scope);
        $membership = $this->addMember($member, $org);
        $memberToken = $this->loginAs($member, $scope, 'organization');
        $members = "/api/v1/organizations/{$org->uuid}/members";

        $this->as($memberToken)->getJson($members)->assertOk();

        $this->as($adminToken)->patchJson("{$members}/{$membership->id}", ['status' => 'suspended'])->assertOk();
        $this->as($memberToken)->getJson($members)->assertForbidden();
        $scopes = $this->as($memberToken)->getJson('/api/v1/me/scopes')->assertOk()->json('data.*.type');
        $this->assertNotContains('organization', $scopes);

        $this->as($adminToken)->patchJson("{$members}/{$membership->id}", ['status' => 'active'])->assertOk();
        $this->as($memberToken)->getJson($members)->assertOk();
    }

    public function test_n6_ended_membership_returns_only_through_an_accepted_invitation(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        [$org, , $adminToken] = $this->organizationWithAdmin();

        foreach (['left', 'removed'] as $ended) {
            $user = User::factory()->create();
            $membership = $this->addMember($user, $org, $ended);

            foreach (['active', 'suspended'] as $status) {
                $this->as($adminToken)
                    ->patchJson("/api/v1/organizations/{$org->uuid}/members/{$membership->id}", ['status' => $status])
                    ->assertUnprocessable();
            }
            $this->assertSame($ended, $membership->fresh()->status);

            $this->accept($org, $user)->assertOk();
            $this->assertSame('active', $membership->fresh()->status);
            $this->assertNull($membership->fresh()->left_at);
        }
    }

    public function test_n6_suspended_member_cannot_reactivate_through_an_invitation(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $org = $this->makeOrganization();
        $user = User::factory()->create();
        $membership = $this->addMember($user, $org, 'suspended');

        $this->accept($org, $user)->assertUnprocessable();
        $this->assertSame('suspended', $membership->fresh()->status);
    }

    // ───────────── R05-11 · R05-12 ─────────────

    public function test_r05_11_restricted_audit_entries_require_fresh_mfa_when_enforced(): void
    {
        $super = $this->userWithRole('super_admin');
        $super->forceFill(['two_factor_confirmed_at' => now()])->save();
        $token = $this->loginAs($super);
        $entry = activity('rbac')->tap(fn ($a) => $a->sensitivity = 'restricted')->log('restricted-entry');
        $show = "/api/v1/admin/audit-logs/{$entry->getKey()}";

        $this->as($token)->getJson($show)->assertOk();

        config(['solaris.mfa.enforce' => true]);

        $this->as($token)->getJson($show)->assertForbidden();
        $this->as($token)->getJson('/api/v1/admin/audit-logs?per_page=100')->assertOk()
            ->assertJsonMissing(['description' => 'restricted-entry']);
    }

    public function test_r05_12_audit_entry_does_not_expose_the_causer_profile(): void
    {
        $country = $this->makeCountry('AA');
        $org = $this->makeOrganization($country);
        $scope = AccessScope::forCountry($country);
        $viewer = $this->userWithRole('platform_admin', $scope);
        $outsider = User::factory()->create(['phone' => '+15550009999', 'birth_date' => '1990-01-02']);

        $entry = activity('org')->causedBy($outsider)->performedOn($org)
            ->tap(fn ($a) => $a->organization_id = $org->getKey())->log('organization.updated');

        $causer = $this->as($this->loginAs($viewer, $scope, 'administration'))
            ->getJson("/api/v1/admin/audit-logs/{$entry->getKey()}")
            ->assertOk()->json('causer');

        $this->assertSame($outsider->uuid, $causer['uuid']);
        $this->assertSame([], array_diff(array_keys($causer), ['uuid', 'first_name', 'last_name', 'display_name']));
    }

    // ───────────── R05-08 · R05-15 ─────────────

    public function test_r05_08_text_changed_during_review_goes_back_to_draft_and_its_editor_cannot_publish_it(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $country = $this->makeCountry('AA');
        $scope = AccessScope::forCountry($country);
        $author = $this->loginAs($this->userWithRole('program_officer', $scope), $scope, 'program_management');
        $editor = $this->loginAs($this->userWithRole('platform_admin', $scope), $scope, 'administration');
        $reviewer = $this->loginAs($this->userWithRole('platform_admin', $scope), $scope, 'administration');

        $uuid = $this->as($author)->postJson('/api/v1/admin/success-stories', $this->storyPayload($country->id))
            ->assertCreated()->json('data.uuid');
        $story = "/api/v1/admin/success-stories/{$uuid}";
        $this->as($author)->patchJson("{$story}/consent", ['consent_status' => 'not_required'])->assertOk();
        $this->as($author)->postJson("{$story}/submit")->assertOk();

        $this->as($editor)->patchJson($story, ['body' => array_fill_keys(['ar', 'en', 'de'], 'Changed success story text')])->assertOk();
        $this->assertSame('draft', SuccessStory::query()->where('uuid', $uuid)->value('status'));
        $this->as($reviewer)->postJson("{$story}/publish")->assertUnprocessable();

        $this->as($editor)->postJson("{$story}/submit")->assertOk();
        $this->as($editor)->postJson("{$story}/publish")->assertForbidden();
        $this->as($reviewer)->postJson("{$story}/publish")->assertOk();
    }

    public function test_r05_15_story_cannot_be_linked_to_an_organization_outside_the_actor_scope(): void
    {
        $country = $this->makeCountry('AA');
        $region = $this->makeRegion($country);
        $scope = AccessScope::forRegion($region);
        $token = $this->loginAs($this->userWithRole('program_officer', $scope), $scope, 'program_management');
        $inside = $this->makeOrganization($country, $region);
        $withoutRegion = $this->makeOrganization($country);

        $this->as($token)->postJson('/api/v1/admin/success-stories',
            $this->storyPayload($country->id, $region->id, $withoutRegion->id))->assertJsonValidationErrors('organization_id');
        $this->as($token)->postJson('/api/v1/admin/success-stories',
            $this->storyPayload($country->id, $region->id, $inside->id))->assertCreated();
    }

    // ───────────── N-7 ─────────────

    public function test_n7_export_download_respects_expiry_and_current_permission(): void
    {
        Storage::fake('local');
        $owner = $this->userWithRole('platform_admin');
        $export = $this->completedExport($owner);
        $url = "/api/v1/admin/report-exports/{$export->uuid}";
        $token = $this->loginAs($owner);

        $this->as($token)->getJson($url)->assertOk();
        $this->as($token)->get("{$url}/download")->assertOk();

        $export->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->as($token)->get("{$url}/download")->assertNotFound();

        $export->forceFill(['expires_at' => now()->addHour()])->save();
        DB::table('model_has_roles')->where('model_id', $owner->getKey())->update(['expires_at' => now()->subMinute()]);
        $this->as($token)->getJson($url)->assertForbidden();
        $this->as($token)->getJson("{$url}/download")->assertForbidden();
    }

    // ───────────── N-9 ─────────────

    public function test_n9_authorized_admin_can_update_a_region_policy(): void
    {
        $policy = RegionAccessPolicy::query()->create([
            'policy_key' => 'courses.free_access', 'value' => true, 'is_active' => true,
        ]);

        $this->as($this->loginAs($this->userWithRole('super_admin')))
            ->patchJson("/api/v1/admin/region-policies/{$policy->id}", ['is_active' => false])
            ->assertOk();
        $this->assertFalse((bool) $policy->fresh()->is_active);

        $this->as($this->loginAs(User::factory()->create()))
            ->patchJson("/api/v1/admin/region-policies/{$policy->id}", ['is_active' => true])
            ->assertForbidden();
    }

    public function test_n9_super_admin_can_create_region_policy_and_non_admin_cannot(): void
    {
        $payload = [
            'policy_key' => 'courses.free_access',
            'country_id' => null,
            'region_id' => null,
            'value' => true,
            'is_active' => true,
        ];

        $adminToken = $this->loginAs($this->userWithRole('super_admin'));

        $this->as($adminToken)
            ->postJson('/api/v1/admin/region-policies', $payload)
            ->assertCreated();

        $this->assertDatabaseHas('region_policies', [
            'policy_key' => 'courses.free_access',
            'value' => json_encode(true),
            'is_active' => true,
        ]);

        $userToken = $this->loginAs(User::factory()->create());

        $this->as($userToken)
            ->postJson('/api/v1/admin/region-policies', $payload)
            ->assertForbidden();
    }

    public function test_n9_super_admin_can_delete_region_policy_and_non_admin_cannot(): void
    {
        $admin = $this->userWithRole('super_admin');

        $policy = RegionAccessPolicy::query()->create([
            'policy_key' => 'courses.free_access',
            'value' => true,
            'is_active' => true,
            'created_by' => $admin->getKey(),
            'updated_by' => $admin->getKey(),
        ]);

        $userToken = $this->loginAs(User::factory()->create());

        $this->as($userToken)
            ->deleteJson("/api/v1/admin/region-policies/{$policy->getKey()}")
            ->assertForbidden();

        $this->assertDatabaseHas('region_policies', [
            'id' => $policy->getKey(),
        ]);

        $adminToken = $this->loginAs($admin);

        $this->as($adminToken)
            ->deleteJson("/api/v1/admin/region-policies/{$policy->getKey()}")
            ->assertOk();

        $this->assertDatabaseMissing('region_policies', [
            'id' => $policy->getKey(),
        ]);
    }
    public function test_n9_super_admin_can_list_region_policies_and_non_admin_cannot(): void
{
    $adminToken = $this->loginAs($this->userWithRole('super_admin'));

    $this->as($adminToken)
        ->getJson('/api/v1/admin/region-policies')
        ->assertOk();

    $userToken = $this->loginAs(User::factory()->create());

    $this->as($userToken)
        ->getJson('/api/v1/admin/region-policies')
        ->assertForbidden();
}

public function test_region_policy_service_returns_global_default_for_unscoped_user(): void
{
    $admin = $this->userWithRole('super_admin');

    RegionAccessPolicy::query()->create([
        'policy_key' => 'courses.free_access',
        'country_id' => null,
        'region_id' => null,
        'value' => true,
        'is_active' => true,
        'created_by' => $admin->getKey(),
        'updated_by' => $admin->getKey(),
    ]);

    $user = User::factory()->create([
        'country_id' => null,
        'region_id' => null,
    ]);

    $value = app(\App\Services\RegionPolicyService::class)
        ->get('courses.free_access', $user);

    $this->assertTrue($value);
}

public function test_region_policy_service_rejects_unknown_key(): void
{
    $user = User::factory()->create();

    $this->expectException(\InvalidArgumentException::class);

    app(\App\Services\RegionPolicyService::class)
        ->get('unknown.policy.key', $user);
}

    // ───────────── أدوات ─────────────

    /** @return array{0: Organization, 1: AccessScope, 2: string} */
    private function organizationWithAdmin(): array
    {
        $org = $this->makeOrganization();
        $scope = AccessScope::forOrganization($org);
        $admin = $this->userWithRole('organization_admin', $scope);
        $this->addMember($admin, $org);

        return [$org, $scope, $this->loginAs($admin, $scope, 'organization')];
    }

    private function accept(Organization $org, User $user): TestResponse
    {
        $token = Str::random(64);
        (new OrganizationInvitation)->forceFill([
            'organization_id' => $org->getKey(),
            'email' => $user->email,
            'membership_type' => 'member',
            'token_hash' => hash('sha256', $token),
            'status' => 'pending',
            'expires_at' => now()->addDay(),
            'invited_by' => User::factory()->create()->getKey(),
        ])->save();

        return $this->as($this->loginAs($user))->postJson('/api/v1/invitations/accept', ['token' => $token]);
    }

    private function storyPayload(int $countryId, ?int $regionId = null, ?int $organizationId = null): array
    {
        return [
            'title' => ['ar' => 'قصة', 'en' => 'Story', 'de' => 'Geschichte'],
            'body' => array_fill_keys(['ar', 'en', 'de'], 'Original success story text'),
            'country_id' => $countryId,
            'region_id' => $regionId,
            'organization_id' => $organizationId,
        ];
    }

    private function completedExport(User $owner): ReportExport
    {
        Storage::disk('local')->put('report-exports/test.csv', "ID\n1\n");
        $export = ReportExport::create(['user_id' => $owner->getKey(), 'report_key' => 'users', 'format' => 'csv', 'filters' => []]);
        $export->forceFill([
            'status' => 'completed',
            'file_path' => 'report-exports/test.csv',
            'completed_at' => now(),
            'expires_at' => now()->addHour(),
        ])->save();

        return $export;
    }
}
