<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Models\AccessScope;
use App\Models\MetricSnapshot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class MetricsApiTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_unauthenticated_requests_return_401(): void
    {
        $this->getJson('/api/v1/admin/metrics')->assertUnauthorized();
    }

    public function test_daily_snapshot_values_and_dimensions_are_returned(): void
    {
        $this->createDailySnapshot('users.by_status', '2025-01-06', '7', ['status' => 'active']);
        $user = $this->userWithRole('program_officer');

        $response = $this->readMetrics($user, null, [
            'keys' => ['users.by_status'],
            'period' => 'day',
            'from' => '2025-01-06',
            'to' => '2025-01-06',
        ])->assertOk();

        $this->assertSame('users.by_status', $response->json('data.0.metric_key'));
        $this->assertSame(['status' => 'active'], $response->json('data.0.dimensions'));
        $this->assertSame('last', $response->json('data.0.aggregation'));
        $this->assertSame('7.0000', $response->json('data.0.series.0.value'));
    }

    public function test_metric_snapshot_relations_resolve_country_region_and_organization(): void
    {
        $country = $this->makeCountry('SY');
        $region = $this->makeRegion($country);
        $organization = $this->makeOrganization($country, $region);
        $snapshot = new MetricSnapshot([
            'country_id' => $country->getKey(),
            'region_id' => $region->getKey(),
            'organization_id' => $organization->getKey(),
        ]);

        $this->assertTrue($country->is($snapshot->country));
        $this->assertTrue($region->is($snapshot->region));
        $this->assertTrue($organization->is($snapshot->organization));
    }

    public function test_week_aggregates_flows_by_sum_and_balances_by_last_snapshot(): void
    {
        $this->createDailySnapshot('users.registered', '2025-01-06', '2');
        $this->createDailySnapshot('users.registered', '2025-01-07', '3');
        $this->createDailySnapshot('users.registered', '2025-01-12', '4');
        $this->createDailySnapshot('users.active', '2025-01-06', '10');
        $this->createDailySnapshot('users.active', '2025-01-07', '11');
        $this->createDailySnapshot('users.active', '2025-01-12', '12');
        $this->createDailySnapshot('users.by_status', '2025-01-06', '4', ['status' => 'active']);
        $this->createDailySnapshot('users.by_status', '2025-01-12', '6', ['status' => 'active']);
        $user = $this->userWithRole('program_officer');

        $response = $this->readMetrics($user, null, [
            'keys' => ['users.registered', 'users.active', 'users.by_status'],
            'period' => 'week',
            'from' => '2025-01-06',
            'to' => '2025-01-12',
        ])->assertOk();

        $flow = $this->metricGroup($response->json('data'), 'users.registered');
        $balance = $this->metricGroup($response->json('data'), 'users.active');
        $distribution = $this->metricGroup($response->json('data'), 'users.by_status');

        $this->assertSame('sum', $flow['aggregation']);
        $this->assertSame('9.0000', $flow['series'][0]['value']);
        $this->assertSame('2025-01-06', $flow['series'][0]['period_start']);
        $this->assertSame('2025-01-12', $flow['series'][0]['period_end']);
        $this->assertSame('12.0000', $balance['series'][0]['value']);
        $this->assertSame('2025-01-12', $balance['series'][0]['snapshot_date']);
        $this->assertSame(['status' => 'active'], $distribution['dimensions']);
        $this->assertSame('6.0000', $distribution['series'][0]['value']);
    }

    public function test_month_groups_daily_snapshots_into_calendar_months(): void
    {
        $this->createDailySnapshot('users.registered', '2025-01-30', '2');
        $this->createDailySnapshot('users.registered', '2025-01-31', '3');
        $this->createDailySnapshot('users.registered', '2025-02-01', '4');
        $this->createDailySnapshot('users.active', '2025-01-30', '10');
        $this->createDailySnapshot('users.active', '2025-01-31', '11');
        $this->createDailySnapshot('users.active', '2025-02-01', '12');
        $user = $this->userWithRole('program_officer');

        $response = $this->readMetrics($user, null, [
            'keys' => ['users.registered', 'users.active'],
            'period' => 'month',
            'from' => '2025-01-01',
            'to' => '2025-02-28',
        ])->assertOk();

        $flow = $this->metricGroup($response->json('data'), 'users.registered');
        $balance = $this->metricGroup($response->json('data'), 'users.active');

        $this->assertSame('2025-01-01', $flow['series'][0]['period_start']);
        $this->assertSame('2025-01-31', $flow['series'][0]['period_end']);
        $this->assertSame('5.0000', $flow['series'][0]['value']);
        $this->assertSame('4.0000', $flow['series'][1]['value']);
        $this->assertSame('11.0000', $balance['series'][0]['value']);
        $this->assertSame('12.0000', $balance['series'][1]['value']);
    }

    public function test_missing_dates_default_to_a_year_ending_yesterday(): void
    {
        Carbon::setTestNow('2025-06-15 01:00:00');
        $user = $this->userWithRole('program_officer');

        $response = $this->readMetrics($user, null, [
            'keys' => ['users.active'],
            'period' => 'month',
        ])->assertOk();

        $this->assertSame('2024-06-14', $response->json('meta.from'));
        $this->assertSame('2025-06-14', $response->json('meta.to'));
        $this->assertSame('day', $response->json('meta.source_period_type'));
    }

    public function test_invalid_filters_and_date_ranges_return_422(): void
    {
        $user = $this->userWithRole('program_officer');

        $this->readMetrics($user, null, [
            'keys' => [],
            'period' => 'day',
        ])->assertUnprocessable();

        $this->readMetrics($user, null, [
            'keys' => ['unknown.metric'],
            'period' => 'day',
        ])->assertUnprocessable();

        $this->readMetrics($user, null, [
            'keys' => ['users.active'],
            'period' => 'day',
            'from' => '2025-1-2',
            'to' => '2025-01-03',
        ])->assertUnprocessable();

        foreach (['quarter', 'year'] as $period) {
            $this->readMetrics($user, null, [
                'keys' => ['users.active'],
                'period' => $period,
            ])->assertUnprocessable();
        }

        $this->readMetrics($user, null, [
            'keys' => ['users.active'],
            'period' => 'day',
            'country' => 999999,
        ])->assertUnprocessable();

        $this->readMetrics($user, null, [
            'keys' => ['users.active'],
            'period' => 'day',
            'region' => 999999,
        ])->assertUnprocessable();

        $this->readMetrics($user, null, [
            'keys' => ['users.active'],
            'period' => 'day',
            'organization' => 999999,
        ])->assertUnprocessable();

        $this->readMetrics($user, null, [
            'keys' => ['users.active'],
            'period' => 'day',
            'from' => '2025-01-02',
            'to' => '2025-01-01',
        ])->assertUnprocessable();

        $this->readMetrics($user, null, [
            'keys' => ['users.active'],
            'period' => 'day',
            'from' => '2024-01-01',
            'to' => '2025-01-01',
        ])->assertOk();

        $this->readMetrics($user, null, [
            'keys' => ['users.active'],
            'period' => 'day',
            'from' => '2024-01-01',
            'to' => '2025-01-02',
        ])->assertUnprocessable();
    }

    public function test_public_scope_parameters_are_mapped_and_id_parameters_are_rejected(): void
    {
        $country = $this->makeCountry('SY');
        $region = $this->makeRegion($country);
        $organization = $this->makeOrganization($country, $region);
        $user = $this->userWithRole('program_officer');

        $response = $this->readMetrics($user, null, [
            'keys' => ['users.active'],
            'period' => 'day',
            'country' => $country->getKey(),
            'region' => $region->getKey(),
            'organization' => $organization->getKey(),
        ])->assertOk();

        $expectedScope = [
            'country_id' => (int) $country->getKey(),
            'region_id' => (int) $region->getKey(),
            'organization_id' => (int) $organization->getKey(),
        ];
        $this->assertSame($expectedScope, $response->json('meta.scope'));

        foreach ([
            'country_id' => 'country',
            'region_id' => 'region',
            'organization_id' => 'organization',
        ] as $legacyParameter => $publicParameter) {
            $this->readMetrics($user, null, [
                'keys' => ['users.active'],
                'period' => 'day',
                $legacyParameter => 1,
            ])->assertUnprocessable()->assertJsonValidationErrors($publicParameter);
        }
    }

    public function test_region_must_belong_to_selected_country(): void
    {
        $user = $this->userWithRole('program_officer');
        $country = $this->makeCountry('SY');
        $region = $this->makeRegion($this->makeCountry('JO'));

        $this->readMetrics($user, null, [
            'keys' => ['users.active'],
            'period' => 'day',
            'country' => $country->getKey(),
            'region' => $region->getKey(),
        ])->assertUnprocessable();
    }

    public function test_organization_must_match_country_and_region_filters(): void
    {
        $user = $this->userWithRole('program_officer');
        $country = $this->makeCountry('SY');
        $region = $this->makeRegion($country);
        $otherCountry = $this->makeCountry('JO');
        $otherRegion = $this->makeRegion($otherCountry);
        $organization = $this->makeOrganization($otherCountry, $otherRegion);
        $filters = [
            'keys' => ['users.active'],
            'period' => 'day',
            'organization' => $organization->getKey(),
        ];

        $this->readMetrics($user, null, [...$filters, 'country' => $country->getKey()])
            ->assertUnprocessable();
        $this->readMetrics($user, null, [...$filters, 'region' => $region->getKey()])
            ->assertUnprocessable();
    }

    public function test_soft_deleted_organization_is_rejected_as_a_filter(): void
    {
        $user = $this->userWithRole('program_officer');
        $organization = $this->makeOrganization();
        $organization->delete();

        $this->readMetrics($user, null, [
            'keys' => ['users.active'],
            'period' => 'day',
            'organization' => $organization->getKey(),
        ])->assertUnprocessable();
    }

    public function test_missing_permission_and_out_of_scope_requests_return_403(): void
    {
        $learner = $this->userWithRole('learner');
        $this->readMetrics($learner, null, [
            'keys' => ['users.active'],
            'period' => 'day',
        ])->assertForbidden();

        $allowedCountry = $this->makeCountry('SY');
        $otherCountry = $this->makeCountry('JO');
        $scope = AccessScope::forCountry($allowedCountry);
        $admin = $this->userWithRole('program_officer', $scope);

        $this->readMetrics($admin, $scope, [
            'keys' => ['users.active'],
            'period' => 'day',
            'country' => $allowedCountry->getKey(),
        ])->assertOk();

        $this->readMetrics($admin, $scope, [
            'keys' => ['users.active'],
            'period' => 'day',
        ])->assertForbidden();

        $this->readMetrics($admin, $scope, [
            'keys' => ['users.active'],
            'period' => 'day',
            'country' => $otherCountry->getKey(),
        ])->assertForbidden();

        $allowedRegion = $this->makeRegion($allowedCountry);
        $otherRegion = $this->makeRegion($otherCountry);
        $regionScope = AccessScope::forRegion($allowedRegion);
        $regionAdmin = $this->userWithRole('program_officer', $regionScope);

        $this->readMetrics($regionAdmin, $regionScope, [
            'keys' => ['users.active'],
            'period' => 'day',
            'region' => $otherRegion->getKey(),
        ])->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $dimensions
     */
    private function createDailySnapshot(string $key, string $date, string $value, array $dimensions = []): void
    {
        ksort($dimensions, SORT_STRING);
        $encodedDimensions = $dimensions === []
            ? '{}'
            : json_encode(
                $dimensions,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            );

        MetricSnapshot::query()->create([
            'metric_key' => $key,
            'period_type' => 'day',
            'period_start' => $date,
            'period_end' => $date,
            'dimensions' => $dimensions,
            'dimensions_hash' => $dimensions === [] ? '' : hash('sha256', $encodedDimensions),
            'value' => $value,
            'computed_at' => now(),
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $data
     * @return array<string, mixed>
     */
    private function metricGroup(array $data, string $key): array
    {
        foreach ($data as $group) {
            if ($group['metric_key'] === $key) {
                return $group;
            }
        }

        $this->fail("Metric group {$key} was not returned.");
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function readMetrics(User $user, ?AccessScope $scope, array $query): TestResponse
    {
        return $this->withToken($this->loginAs($user, $scope))
            ->getJson('/api/v1/admin/metrics?'.http_build_query($query));
    }
}
