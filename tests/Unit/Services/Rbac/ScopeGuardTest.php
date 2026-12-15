<?php

namespace Tests\Unit\Services\Rbac;

use App\Models\AccessScope;
use App\Models\AccountTypeRequest;
use App\Models\MetricSnapshot;
use App\Models\NotificationDelivery;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\OrganizationMembership;
use App\Models\RegionAccessPolicy;
use App\Models\ReportExport;
use App\Models\SuccessStory;
use App\Models\User;
use App\Models\UserLanguage;
use App\Models\UserRegionChange;
use App\Models\UserSession;
use App\Policies\ScopeGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class ScopeGuardTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    public function test_covers_country_region_descendants_and_organization_scope(): void
    {
        $country = $this->makeCountry('SY');
        $otherCountry = $this->makeCountry('JO');
        $root = $this->makeRegion($country);
        $child = $this->makeRegion($country, $root);
        $otherRegion = $this->makeRegion($otherCountry);
        $organization = $this->makeOrganization($country, $child);
        $otherOrganization = $this->makeOrganization($otherCountry, $otherRegion);
        $countryScope = AccessScope::forCountry($country);

        $countryOfficer = $this->actAs(
            $this->userWithRole('program_officer', $countryScope),
            $countryScope,
            'program_management',
        );
        $insideCountry = User::factory()->create(['country_id' => $country->id, 'region_id' => $child->id]);
        $outsideCountry = User::factory()->create(['country_id' => $otherCountry->id, 'region_id' => $otherRegion->id]);

        $this->assertTrue(ScopeGuard::covers($countryOfficer, $insideCountry, 'users.view'));
        $this->assertFalse(ScopeGuard::covers($countryOfficer, $outsideCountry, 'users.view'));
        $this->assertTrue(ScopeGuard::covers($countryOfficer, $organization, 'organizations.view'));
        $this->assertFalse(ScopeGuard::covers($countryOfficer, $otherOrganization, 'organizations.view'));

        $regionScope = AccessScope::forRegion($root);
        $regionOfficer = $this->actAs(
            $this->userWithRole('program_officer', $regionScope),
            $regionScope,
            'program_management',
        );
        $this->assertTrue(ScopeGuard::covers($regionOfficer, $insideCountry, 'users.view'));
        $this->assertTrue(ScopeGuard::covers($regionOfficer, $organization, 'organizations.view'));
        $this->assertFalse(ScopeGuard::covers($regionOfficer, $outsideCountry, 'users.view'));

        $organizationScope = AccessScope::forOrganization($organization);
        $organizationAdmin = $this->actAs(
            $this->userWithRole('organization_admin', $organizationScope),
            $organizationScope,
            'organization',
        );
        $this->addMember($insideCountry, $organization);

        $this->assertTrue(ScopeGuard::covers($organizationAdmin, $insideCountry));
        $this->assertTrue(ScopeGuard::covers($organizationAdmin, $organization, 'organizations.view'));
        $this->assertFalse(ScopeGuard::covers($organizationAdmin, $otherOrganization, 'organizations.view'));
    }

    public function test_authorize_distinguishes_allowed_visible_and_out_of_scope_records(): void
    {
        $country = $this->makeCountry('SY');
        $otherCountry = $this->makeCountry('JO');
        $scope = AccessScope::forCountry($country);
        $officer = $this->actAs(
            $this->userWithRole('program_officer', $scope),
            $scope,
            'program_management',
        );
        $inside = User::factory()->create(['country_id' => $country->id]);
        $outside = User::factory()->create(['country_id' => $otherCountry->id]);

        $this->assertTrue(ScopeGuard::authorize($officer, 'users.view', $inside)->allowed());
        $this->assertTrue(ScopeGuard::authorize($officer, 'users.update', $inside, 'users.view')->denied());
        $this->assertSame(404, ScopeGuard::authorize($officer, 'users.view', $outside)->status());

        $learner = $this->actAs($this->userWithRole('learner'));
        $this->assertTrue(ScopeGuard::authorize($learner, 'users.view')->denied());
    }

    public function test_mfa_denial_from_authorize_is_written_to_activity_log(): void
    {
        config(['solaris.mfa.mode' => 'enforce']);
        $organization = $this->makeOrganization();
        $scope = AccessScope::forOrganization($organization);
        $admin = $this->actAs(
            $this->userWithRole('organization_admin', $scope),
            $scope,
            'organization',
        );

        $decision = ScopeGuard::authorize($admin, 'roles.assign');

        $this->assertTrue($decision->denied());
        $this->assertSame(
            'denied',
            json_decode(DB::table('activity_log')->where([
                'log_name' => 'security',
                'event' => 'mfa_required',
            ])->value('properties'), true)['decision']
        );
    }

    public function test_scope_covers_supported_models_by_country_region_and_organization(): void
    {
        $country = $this->makeCountry('SY');
        $root = $this->makeRegion($country);
        $child = $this->makeRegion($country, $root);
        $organization = $this->makeOrganization($country, $child);
        $owner = User::factory()->create(['country_id' => $country->id, 'region_id' => $child->id]);

        $countryScope = AccessScope::forCountry($country);
        $regionScope = AccessScope::forRegion($root);
        $organizationScope = AccessScope::forOrganization($organization);
        $globalScope = $this->globalScope();

        $request = new AccountTypeRequest([
            'user_id' => $owner->id,
            'region_id' => $child->id,
            'organization_id' => $organization->id,
        ]);
        $membership = new OrganizationMembership(['organization_id' => $organization->id]);
        $invitation = new OrganizationInvitation(['organization_id' => $organization->id]);
        $session = new UserSession(['user_id' => $owner->id]);
        $delivery = new NotificationDelivery(['user_id' => $owner->id]);
        $language = new UserLanguage(['user_id' => $owner->id]);
        $regionChange = new UserRegionChange([
            'old_country_id' => $country->id,
            'old_region_id' => $child->id,
        ]);
        $story = new SuccessStory([
            'country_id' => $country->id,
            'region_id' => $child->id,
            'organization_id' => $organization->id,
        ]);
        $snapshot = new MetricSnapshot([
            'country_id' => $country->id,
            'region_id' => $child->id,
            'organization_id' => $organization->id,
        ]);
        $export = new ReportExport([
            'filters' => ['country_id' => $country->id, 'region_id' => $child->id],
            'organization_id' => $organization->id,
        ]);
        $countryPolicy = new RegionAccessPolicy(['country_id' => $country->id]);
        $regionPolicy = new RegionAccessPolicy(['country_id' => $country->id, 'region_id' => $child->id]);
        $globalPolicy = new RegionAccessPolicy;

        foreach ([
            $request,
            $organization,
            $membership,
            $invitation,
            $session,
            $delivery,
            $language,
            $regionChange,
            $story,
            $snapshot,
            $export,
            $countryPolicy,
            $regionPolicy,
            $globalPolicy,
        ] as $model) {
            $this->assertTrue(ScopeGuard::scopeCovers($globalScope, $model));
        }

        $this->assertTrue(ScopeGuard::scopeCovers($countryScope, $request));
        $this->assertTrue(ScopeGuard::scopeCovers($countryScope, $organization));
        $this->assertTrue(ScopeGuard::scopeCovers($countryScope, $membership));
        $this->assertTrue(ScopeGuard::scopeCovers($countryScope, $invitation));
        $this->assertTrue(ScopeGuard::scopeCovers($countryScope, $session));
        $this->assertTrue(ScopeGuard::scopeCovers($countryScope, $delivery));
        $this->assertTrue(ScopeGuard::scopeCovers($countryScope, $language));
        $this->assertTrue(ScopeGuard::scopeCovers($countryScope, $regionChange));
        $this->assertTrue(ScopeGuard::scopeCovers($countryScope, $story));
        $this->assertTrue(ScopeGuard::scopeCovers($countryScope, $snapshot));
        $this->assertTrue(ScopeGuard::scopeCovers($countryScope, $export));
        $this->assertTrue(ScopeGuard::scopeCovers($countryScope, $countryPolicy));

        $this->assertTrue(ScopeGuard::scopeCovers($regionScope, $request));
        $this->assertTrue(ScopeGuard::scopeCovers($regionScope, $regionChange));
        $this->assertTrue(ScopeGuard::scopeCovers($regionScope, $story));
        $this->assertTrue(ScopeGuard::scopeCovers($regionScope, $snapshot));
        $this->assertTrue(ScopeGuard::scopeCovers($regionScope, $export));
        $this->assertTrue(ScopeGuard::scopeCovers($regionScope, $countryPolicy));
        $this->assertTrue(ScopeGuard::scopeCovers($regionScope, $regionPolicy));

        $this->addMember($owner, $organization);
        $this->assertTrue(ScopeGuard::scopeCovers($organizationScope, $owner));
        $this->assertTrue(ScopeGuard::scopeCovers($organizationScope, $request));
        $this->assertTrue(ScopeGuard::scopeCovers($organizationScope, $membership));
        $this->assertTrue(ScopeGuard::scopeCovers($organizationScope, $invitation));
        $this->assertTrue(ScopeGuard::scopeCovers($organizationScope, $story));
        $this->assertTrue(ScopeGuard::scopeCovers($organizationScope, $snapshot));
        $this->assertTrue(ScopeGuard::scopeCovers($organizationScope, $export));
        $this->assertFalse(ScopeGuard::scopeCovers($countryScope, new class extends Model {}));
    }

    public function test_visible_queries_apply_each_scope_type_to_supported_models(): void
    {
        $country = $this->makeCountry('SY');
        $root = $this->makeRegion($country);
        $organization = $this->makeOrganization($country, $root);
        $countryScope = AccessScope::forCountry($country);
        $regionScope = AccessScope::forRegion($root);
        $organizationScope = AccessScope::forOrganization($organization);

        $countryOfficer = $this->actAs(
            $this->userWithRole('program_officer', $countryScope),
            $countryScope,
            'program_management',
        );
        $regionOfficer = $this->actAs(
            $this->userWithRole('program_officer', $regionScope),
            $regionScope,
            'program_management',
        );
        $organizationOfficer = $this->actAs(
            $this->userWithRole('program_officer', $organizationScope),
            $organizationScope,
            'program_management',
        );
        $globalAdmin = $this->actAs($this->userWithRole('super_admin'), null, 'administration');
        $learner = $this->actAs($this->userWithRole('learner'));

        $models = [
            User::class,
            Organization::class,
            AccountTypeRequest::class,
            OrganizationMembership::class,
            OrganizationInvitation::class,
            UserSession::class,
            NotificationDelivery::class,
            UserLanguage::class,
            UserRegionChange::class,
            SuccessStory::class,
            MetricSnapshot::class,
            ReportExport::class,
            RegionAccessPolicy::class,
        ];

        foreach ([$countryOfficer, $regionOfficer, $organizationOfficer] as $scopedOfficer) {
            foreach ($models as $modelClass) {
                $query = ScopeGuard::visibleTo($modelClass::query(), $scopedOfficer, 'users.view_any');
                $this->assertNotSame('', $query->toSql());
            }
        }

        $globalQuery = ScopeGuard::visibleTo(User::query(), $globalAdmin, 'users.view_any');
        $this->assertSame(User::query()->toSql(), $globalQuery->toSql());
        $emptyQuery = ScopeGuard::visibleTo(User::query(), $learner, 'users.view_any');
        $this->assertStringContainsString('1 = 0', $emptyQuery->toSql());

        $unsupported = new class extends Model {};
        $this->assertStringContainsString(
            '1 = 0',
            ScopeGuard::visibleTo($unsupported->newQuery(), $countryOfficer, 'users.view_any')->toSql(),
        );
    }
}
