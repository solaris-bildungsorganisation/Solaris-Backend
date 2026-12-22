<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Models\AccessScope;
use App\Models\AccountTypeRequest;
use App\Models\OrganizationInvitation;
use App\Models\OrganizationMembership;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRegionChange;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithRbac;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        $store = Cache::store('array')->getStore();
        if ($store instanceof ArrayStore) {
            $store->flush();
        }
        $this->seedRbac();
    }

    public function test_dashboard_counts_are_aggregated_and_scoped_to_country(): void
    {
        $countryA = $this->makeCountry('SY');
        $countryB = $this->makeCountry('JO');
        $scopeA = AccessScope::forCountry($countryA);
        $admin = $this->userWithRole('program_officer', $scopeA);

        $recentActive = User::factory()->create(['country_id' => $countryA->id]);
        $olderBlocked = User::factory()->create(['country_id' => $countryA->id, 'status' => 'blocked']);
        $futureUser = User::factory()->create(['country_id' => $countryA->id, 'status' => 'suspended']);
        $this->setCreatedAt($recentActive, now()->subDays(5));
        $this->setCreatedAt($olderBlocked, now()->subDays(45));
        $this->setCreatedAt($futureUser, now()->addDay());

        $outsideUser = User::factory()->create(['country_id' => $countryB->id]);
        $this->setCreatedAt($outsideUser, now()->subDays(2));

        $this->makeOrganization($countryA, null, 'ngo', 'active');
        $this->makeOrganization($countryA, null, 'ngo', 'pending');
        $this->makeOrganization($countryB, null, 'ngo', 'active');

        $this->createAccountTypeRequest($recentActive, 'pending');
        $this->createAccountTypeRequest($olderBlocked, 'under_review');
        $this->createAccountTypeRequest($outsideUser, 'pending');
        $this->createRegionChange($recentActive, $countryA->id, 'pending');
        $this->createRegionChange($outsideUser, $countryB->id, 'pending');

        $response = $this->withToken($this->loginAs($admin, $scopeA, 'program_management'))
            ->getJson('/api/v1/admin/dashboard');

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'cards' => [['key', 'value', 'label']],
                    'generated_at',
                ],
            ])
            ->assertJsonPath('data.cards.0.key', 'users_by_status')
            ->assertJsonPath('data.cards.0.value.active', 1)
            ->assertJsonPath('data.cards.0.value.blocked', 1)
            ->assertJsonPath('data.cards.0.value.suspended', 1)
            ->assertJsonPath('data.cards.1.value', 1)
            ->assertJsonPath('data.cards.2.value', 1)
            ->assertJsonPath('data.cards.3.value', 2)
            ->assertJsonPath('data.cards.4.value', 1);
    }

    public function test_organization_stats_are_limited_to_the_admins_organization(): void
    {
        $organizationA = $this->makeOrganization(type: 'ngo');
        $organizationB = $this->makeOrganization(type: 'employer');
        $scopeA = AccessScope::forOrganization($organizationA);
        $admin = $this->userWithRole('organization_admin', $scopeA);

        $activeLearner = User::factory()->create();
        $activeInstructor = User::factory()->create();
        $formerStaff = User::factory()->create();
        $this->createMembership($organizationA->id, $activeLearner->id, 'learner', 'active', now()->subDays(2));
        $this->createMembership($organizationA->id, $activeInstructor->id, 'instructor', 'active', now()->subDays(45));
        $this->createMembership($organizationA->id, $formerStaff->id, 'staff', 'left', now()->subDays(3));
        $futureMember = User::factory()->create();
        $this->createMembership($organizationA->id, $futureMember->id, 'learner', 'active', now()->addDay());

        $outsideMember = User::factory()->create();
        $this->createMembership($organizationB->id, $outsideMember->id, 'learner', 'active', now()->subDays(1));

        OrganizationInvitation::query()->create([
            'organization_id' => $organizationA->id,
            'email' => 'pending@example.test',
            'membership_type' => 'learner',
            'token_hash' => hash('sha256', Str::random(50)),
            'invited_by' => $admin->id,
            'expires_at' => now()->addDay(),
        ]);
        OrganizationInvitation::query()->create([
            'organization_id' => $organizationA->id,
            'email' => 'expired@example.test',
            'membership_type' => 'learner',
            'token_hash' => hash('sha256', Str::random(50)),
            'invited_by' => $admin->id,
            'expires_at' => now()->subDay(),
        ]);

        $token = $this->loginAs($admin, $scopeA, 'organization');
        $this->withToken($token)
            ->getJson("/api/v1/organizations/{$organizationA->uuid}/stats")
            ->assertOk()
            ->assertJsonPath('data.cards.0.value.learner', 2)
            ->assertJsonPath('data.cards.0.value.instructor', 1)
            ->assertJsonPath('data.cards.0.value.staff', 1)
            ->assertJsonPath('data.cards.1.value.active', 3)
            ->assertJsonPath('data.cards.1.value.left', 1)
            ->assertJsonPath('data.cards.2.value', 2)
            ->assertJsonPath('data.cards.3.value', 1)
            ->assertJsonStructure(['data' => ['generated_at']]);

        $this->withToken($token)
            ->getJson("/api/v1/organizations/{$organizationB->uuid}/stats")
            ->assertNotFound();
    }

    public function test_learner_is_forbidden_from_both_dashboard_endpoints(): void
    {
        $organization = $this->makeOrganization();
        $learner = $this->userWithRole('learner');
        $token = $this->loginAs($learner);

        $this->withToken($token)->getJson('/api/v1/admin/dashboard')->assertForbidden();
        $this->withToken($token)
            ->getJson("/api/v1/organizations/{$organization->uuid}/stats")
            ->assertForbidden();
    }

    public function test_dashboard_cache_keys_are_separate_for_different_scopes(): void
    {
        $countryA = $this->makeCountry('SY');
        $countryB = $this->makeCountry('JO');
        $scopeA = AccessScope::forCountry($countryA);
        $scopeB = AccessScope::forCountry($countryB);
        $admin = $this->userWithRole('program_officer', $scopeA);
        $this->grantRole($admin, 'program_officer', $scopeB);

        $this->withToken($this->loginAs($admin, $scopeA, 'program_management'))
            ->getJson('/api/v1/admin/dashboard')
            ->assertOk();
        $keysAfterScopeA = $this->dashboardCacheKeys();

        $this->withToken($this->loginAs($admin, $scopeB, 'program_management'))
            ->getJson('/api/v1/admin/dashboard')
            ->assertOk();
        $keysAfterScopeB = $this->dashboardCacheKeys();

        $this->assertCount(1, $keysAfterScopeA);
        $this->assertCount(2, $keysAfterScopeB);
        $this->assertNotSame($keysAfterScopeB[0], $keysAfterScopeB[1]);
    }

    public function test_dashboard_cache_keys_are_separate_for_different_users_in_the_same_scope(): void
    {
        $country = $this->makeCountry('SY');
        $scope = AccessScope::forCountry($country);
        $firstAdmin = $this->userWithRole('program_officer', $scope);
        $secondAdmin = $this->userWithRole('program_officer', $scope);

        $this->withToken($this->loginAs($firstAdmin, $scope, 'program_management'))
            ->getJson('/api/v1/admin/dashboard')
            ->assertOk();

        $keysAfterFirstUser = $this->dashboardCacheKeys();

        $this->withToken($this->loginAs($secondAdmin, $scope, 'program_management'))
            ->getJson('/api/v1/admin/dashboard')
            ->assertOk();

        $keysAfterSecondUser = $this->dashboardCacheKeys();

        $this->assertCount(1, $keysAfterFirstUser);
        $this->assertCount(2, $keysAfterSecondUser);
        $this->assertNotSame($keysAfterSecondUser[0], $keysAfterSecondUser[1]);
    }

    public function test_organization_stats_cache_keys_are_separate_for_different_organizations(): void
    {
        $firstOrganization = $this->makeOrganization(type: 'ngo');
        $secondOrganization = $this->makeOrganization(type: 'employer');
        $admin = $this->userWithRole('platform_admin');
        $token = $this->loginAs($admin, null, 'administration');

        $this->withToken($token)
            ->getJson("/api/v1/organizations/{$firstOrganization->uuid}/stats")
            ->assertOk();

        $keysAfterFirstOrganization = $this->organizationStatsCacheKeys();

        $this->withToken($token)
            ->getJson("/api/v1/organizations/{$secondOrganization->uuid}/stats")
            ->assertOk();

        $keysAfterSecondOrganization = $this->organizationStatsCacheKeys();

        $this->assertCount(1, $keysAfterFirstOrganization);
        $this->assertCount(2, $keysAfterSecondOrganization);
        $this->assertNotSame($keysAfterSecondOrganization[0], $keysAfterSecondOrganization[1]);
    }

    public function test_dashboard_cache_keys_are_separate_for_different_locales(): void
    {
        $admin = $this->userWithRole('program_officer');
        $token = $this->loginAs($admin, null, 'program_management');

        app()->setLocale('en');
        $this->withToken($token)->getJson('/api/v1/admin/dashboard')->assertOk();
        $keysAfterEnglish = $this->dashboardCacheKeys();

        app()->setLocale('ar');
        $this->withToken($token)->getJson('/api/v1/admin/dashboard')->assertOk();
        $keysAfterArabic = $this->dashboardCacheKeys();

        $this->assertCount(1, $keysAfterEnglish);
        $this->assertCount(2, $keysAfterArabic);
        $this->assertNotSame($keysAfterArabic[0], $keysAfterArabic[1]);
    }

    public function test_authentication_and_permission_denials_are_applied_to_each_endpoint(): void
    {
        $organization = $this->makeOrganization();

        $this->getJson('/api/v1/admin/dashboard')->assertUnauthorized();
        $this->getJson("/api/v1/organizations/{$organization->uuid}/stats")->assertUnauthorized();

        $learner = $this->userWithRole('learner');
        $token = $this->loginAs($learner);
        $this->withToken($token)->getJson('/api/v1/admin/dashboard')->assertForbidden();
        $this->withToken($token)
            ->getJson("/api/v1/organizations/{$organization->uuid}/stats")
            ->assertForbidden();
    }

    private function createAccountTypeRequest(User $user, string $status): AccountTypeRequest
    {
        $request = AccountTypeRequest::query()->create([
            'user_id' => $user->id,
            'requested_role_id' => Role::query()->where('name', 'mentor')->value('id'),
            'purpose' => 'Dashboard test request',
        ]);
        $request->forceFill(['status' => $status])->save();

        return $request;
    }

    private function createRegionChange(User $user, int $countryId, string $status): UserRegionChange
    {
        $change = UserRegionChange::query()->create([
            'user_id' => $user->id,
            'old_country_id' => $countryId,
            'new_country_id' => $countryId,
            'reason' => 'Dashboard test request',
        ]);
        $change->forceFill(['status' => $status])->save();

        return $change;
    }

    private function createMembership(int $organizationId, int $userId, string $type, string $status, $joinedAt): OrganizationMembership
    {
        return OrganizationMembership::query()->create([
            'organization_id' => $organizationId,
            'user_id' => $userId,
            'membership_type' => $type,
            'status' => $status,
            'joined_at' => $joinedAt,
        ]);
    }

    private function setCreatedAt(User $user, $createdAt): void
    {
        $user->forceFill(['created_at' => $createdAt])->save();
    }

    private function dashboardCacheKeys(): array
    {
        $store = Cache::store('array')->getStore();
        $this->assertInstanceOf(ArrayStore::class, $store);

        return array_values(array_filter(
            array_keys($store->all()),
            static fn (string $key): bool => str_starts_with($key, 'admin07:'),
        ));
    }

    private function organizationStatsCacheKeys(): array
    {
        $store = Cache::store('array')->getStore();
        $this->assertInstanceOf(ArrayStore::class, $store);

        return array_values(array_filter(
            array_keys($store->all()),
            static fn (string $key): bool => str_starts_with($key, 'admin07:'),
        ));
    }
}
