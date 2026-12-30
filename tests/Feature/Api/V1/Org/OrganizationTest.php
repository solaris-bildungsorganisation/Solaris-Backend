<?php

namespace Tests\Feature\Api\V1\Org;

use App\Models\Organization;
use App\Models\User;
use App\Services\OrganizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class OrganizationTest extends TestCase
{
    use InteractsWithRbac;
    use RefreshDatabase;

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

    public function test_organization_list_requires_authentication(): void
    {
        $this->getJson('/api/v1/organizations')
            ->assertUnauthorized();
    }

    public function test_organization_list_filters_by_country_and_returns_pagination_meta(): void
    {
        $countryA = $this->makeCountry('AA');
        $countryB = $this->makeCountry('BB');

        $first = $this->makeOrganization($countryA);
        $second = $this->makeOrganization($countryA);
        $outsideFilter = $this->makeOrganization($countryB);

        $token = $this->loginAs($this->userWithRole('platform_admin'));

        $response = $this->as($token)
            ->getJson('/api/v1/organizations?country='.$countryA->getKey().'&per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 2);

        $this->assertContains(
            $response->json('data.0.uuid'),
            [$first->uuid, $second->uuid]
        );

        $allFiltered = $this->as($token)
            ->getJson('/api/v1/organizations?country='.$countryA->getKey().'&per_page=100')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2);

        $listedUuids = collect($allFiltered->json('data'))
            ->pluck('uuid')
            ->all();

        $this->assertNotContains($outsideFilter->uuid, $listedUuids);
    }

    public function test_my_organizations_are_filtered_by_status_and_paginated(): void
    {
        $user = User::factory()->create();

        $this->addMember($user, $this->makeOrganization());
        $this->addMember($user, $this->makeOrganization());

        $token = $this->loginAs($user);

        $this->as($token)
            ->getJson('/api/v1/me/organizations?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 2);

        $this->as($token)
            ->getJson('/api/v1/me/organizations?status=left&per_page=100')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);
    }

    public function test_organization_service_updates_editable_fields_only(): void
    {
        $actor = User::factory()->create();
        $organization = $this->makeOrganization();

        $originalStatus = $organization->status;
        $originalSlug = $organization->slug;

        $updated = app(OrganizationService::class)->update($actor, $organization, [
            'email' => 'close05-updated@example.test',
            'status' => 'archived',
            'slug' => 'forged-slug',
        ]);

        $this->assertSame('close05-updated@example.test', $updated->email);
        $this->assertSame($originalStatus, $updated->status);
        $this->assertSame($originalSlug, $updated->slug);
    }

    public function test_organization_service_allows_valid_status_transitions(): void
    {
        $actor = User::factory()->create();
        $service = app(OrganizationService::class);

        foreach ([
            ['pending', 'active'],
            ['active', 'suspended'],
            ['suspended', 'active'],
        ] as [$from, $to]) {
            $organization = $this->makeOrganization();
            $organization->forceFill(['status' => $from])->save();

            $changed = $service->changeStatus(
                $actor,
                $organization,
                $to,
                'CLOSE-05 feature test'
            );

            $this->assertSame($to, $changed->status);
        }
    }

    public function test_organization_service_rejects_invalid_status_transition(): void
    {
        $actor = User::factory()->create();
        $organization = $this->makeOrganization();
        $organization->forceFill(['status' => 'active'])->save();

        $this->expectException(ValidationException::class);

        app(OrganizationService::class)->changeStatus(
            $actor,
            $organization,
            'pending',
            'Invalid transition'
        );
    }

    public function test_organization_service_verifies_non_archived_organization(): void
    {
        $actor = User::factory()->create();
        $organization = $this->makeOrganization();
        $organization->forceFill(['status' => 'active'])->save();

        $verified = app(OrganizationService::class)->verify($actor, $organization);

        $this->assertEquals($actor->getKey(), $verified->verified_by);
        $this->assertNotNull($verified->verified_at);
    }

    public function test_organization_service_rejects_verifying_archived_organization(): void
    {
        $actor = User::factory()->create();
        $organization = $this->makeOrganization();
        $organization->forceFill(['status' => 'archived'])->save();

        $this->expectException(ValidationException::class);

        app(OrganizationService::class)->verify($actor, $organization);
    }

    public function test_platform_admin_can_create_organizations_with_unique_slugs(): void
    {
        $admin = $this->userWithRole('platform_admin');
        $token = $this->loginAs($admin);

        $payload = [
            'name' => [
                'ar' => 'مؤسسة اختبار التغطية',
                'en' => 'Coverage Organization',
            ],
            'type' => 'ngo',
        ];

        $this->as($token)
            ->postJson('/api/v1/organizations', $payload)
            ->assertCreated();

        $this->as($token)
            ->postJson('/api/v1/organizations', $payload)
            ->assertCreated();

        $this->assertDatabaseHas('organizations', [
            'created_by' => $admin->getKey(),
            'status' => 'pending',
            'type' => 'ngo',
        ]);

        $slugs = Organization::query()
            ->where('created_by', $admin->getKey())
            ->pluck('slug')
            ->all();

        $this->assertCount(2, $slugs);
        $this->assertCount(2, array_unique($slugs));
        $this->assertContains('coverage-organization', $slugs);
    }

    public function test_platform_admin_can_view_an_organization(): void
    {
        $organization = $this->makeOrganization();
        $admin = $this->userWithRole('platform_admin');
        $token = $this->loginAs($admin);

        $this->as($token)
            ->getJson('/api/v1/organizations/'.$organization->getRouteKey())
            ->assertOk();
    }

    public function test_platform_admin_can_update_an_organization(): void
    {
        $organization = $this->makeOrganization();
        $admin = $this->userWithRole('platform_admin');
        $token = $this->loginAs($admin);

        $this->as($token)
            ->patchJson(
                '/api/v1/organizations/'.$organization->getRouteKey(),
                ['email' => 'close05-updated@example.test']
            )
            ->assertOk();

        $this->assertDatabaseHas('organizations', [
            'id' => $organization->getKey(),
            'email' => 'close05-updated@example.test',
        ]);
    }

    public function test_organization_update_rejects_server_managed_fields(): void
    {
        $organization = $this->makeOrganization();
        $admin = $this->userWithRole('platform_admin');
        $token = $this->loginAs($admin);

        $this->as($token)
            ->patchJson(
                '/api/v1/organizations/'.$organization->getRouteKey(),
                ['status' => 'archived']
            )
            ->assertUnprocessable();
    }

    public function test_organization_service_rejects_region_from_another_country(): void
    {
        $countryA = $this->makeCountry('AA');
        $countryB = $this->makeCountry('BB');
        $regionB = $this->makeRegion($countryB);
        $actor = User::factory()->create();

        $this->expectException(ValidationException::class);

        app(OrganizationService::class)->create($actor, [
            'name' => [
                'ar' => 'مؤسسة اختبار المنطقة',
                'en' => 'Region Validation Organization',
            ],
            'type' => 'ngo',
            'country_id' => $countryA->getKey(),
            'region_id' => $regionB->getKey(),
        ]);
    }
}
