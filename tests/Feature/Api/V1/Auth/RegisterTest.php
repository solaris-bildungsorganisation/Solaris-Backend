<?php

namespace Tests\Feature\Api\V1\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class RegisterTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    public function test_registration_saves_a_valid_country_and_region(): void
    {
        $country = $this->makeCountry('AA');
        $region = $this->makeRegion($country);

        $this->postJson('/api/v1/auth/register', [
            'first_name' => 'أحمد',
            'last_name' => 'محمد',
            'email' => 'ahmed@example.test',
            'password' => 'StrongPassword123!',
            'password_confirmation' => 'StrongPassword123!',
            'country_id' => $country->id,
            'region_id' => $region->id,
        ])->assertCreated()
            ->assertJsonPath('data.country_id', $country->id)
            ->assertJsonPath('data.region_id', $region->id);

        $this->assertDatabaseHas('users', [
            'email' => 'ahmed@example.test',
            'country_id' => $country->id,
            'region_id' => $region->id,
        ]);
    }

    public function test_registration_rejects_mismatched_or_incomplete_location(): void
    {
        $country = $this->makeCountry('BB');
        $region = $this->makeRegion($country);
        $otherCountry = $this->makeCountry('CC');
        $payload = [
            'first_name' => 'ليلى',
            'last_name' => 'علي',
            'email' => 'layla@example.test',
            'password' => 'StrongPassword123!',
            'password_confirmation' => 'StrongPassword123!',
            'country_id' => $otherCountry->id,
            'region_id' => $region->id,
        ];

        $this->postJson('/api/v1/auth/register', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('region_id');

        unset($payload['country_id']);
        $this->postJson('/api/v1/auth/register', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('country_id');
    }
}
