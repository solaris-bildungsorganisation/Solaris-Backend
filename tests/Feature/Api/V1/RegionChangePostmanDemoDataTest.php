<?php

namespace Tests\Feature\Api\V1;

use App\Models\Country;
use App\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RegionChangePostmanDemoDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_postman_region_change_workflow_works_against_demo_data(): void
    {
        $password = Str::random(24);
        config(['demo_data.password' => $password]);

        $this->artisan('db:seed', ['--class' => 'DemoDataSeeder'])
            ->assertExitCode(0);

        $requesterToken = $this->postJson('/api/v1/auth/login', [
            'identifier' => 'demo.academic_student@example.test',
            'password' => $password,
        ])->assertOk()->json('access_token');

        $this->getJson('/api/v1/meta/countries')
            ->assertOk();

        $country = Country::query()->where('iso2', 'SY')->firstOrFail();
        $this->getJson("/api/v1/meta/countries/{$country->id}/regions")
            ->assertOk();

        $region = Region::query()
            ->where('country_id', $country->id)
            ->where('code', 'SY-HL')
            ->firstOrFail();

        $this->postJson('/api/v1/auth/register', [
            'first_name' => 'Postman',
            'last_name' => 'Demo',
            'email' => 'postman-demo-registered@example.test',
            'account_type' => 'learner',
            'country_id' => $country->id,
            'region_id' => $region->id,
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertCreated()
            ->assertJsonPath('data.country_id', $country->id)
            ->assertJsonPath('data.region_id', $region->id);

        $request = $this->withToken($requesterToken)
            ->postJson('/api/v1/me/region-change-requests', [
                'new_country_id' => $country->id,
                'new_region_id' => $region->id,
                'reason' => 'Demo request: region change',
            ])->assertCreated()
            ->assertJsonPath('data.status', 'pending');
        $requestUuid = $request->json('data.uuid');

        $requesterRequests = $this->withToken($requesterToken)
            ->getJson('/api/v1/me/region-change-requests')
            ->assertOk();
        $this->assertContains(
            $requestUuid,
            array_column($requesterRequests->json('data'), 'uuid'),
        );

        $adminToken = $this->postJson('/api/v1/auth/login', [
            'identifier' => 'demo.platform_admin@example.test',
            'password' => $password,
        ])->assertOk()->json('access_token');

        $this->app['auth']->forgetGuards();
        $adminPermissions = $this->withToken($adminToken)
            ->getJson('/api/v1/me/permissions')
            ->assertOk()
            ->json('data.permissions');
        $this->assertContains('users.change_region', $adminPermissions);

        $adminRequests = $this->withToken($adminToken)
            ->getJson('/api/v1/admin/region-change-requests?status=pending&per_page=20')
            ->assertOk();
        $this->assertContains(
            $requestUuid,
            array_column($adminRequests->json('data'), 'uuid'),
        );

        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/region-change-requests/{$requestUuid}", [
                'decision' => 'approve',
                'notes' => 'Demo review',
            ])->assertOk()
            ->assertJsonPath('data.status', 'applied');
    }
}
