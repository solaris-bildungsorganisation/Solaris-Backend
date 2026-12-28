<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Models\Country;
use App\Models\Language;
use App\Models\Region;
use App\Services\GeoReferenceCache;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class GeoTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithRbac;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedRbac();
        Cache::flush();
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushAccess();

        return $this->withToken($token);
    }

    public function test_meta_countries_returns_active_countries_without_authentication(): void
    {
        Country::query()->create([
            'iso2' => 'SY', 'iso3' => 'SYR',
            'name' => ['ar' => 'سوريا', 'en' => 'Syria', 'de' => 'Syrien'],
            'phone_code' => '+963', 'policy_group' => 'syria', 'is_active' => true,
        ]);
        Country::query()->create([
            'iso2' => 'XX', 'iso3' => 'XXX',
            'name' => ['ar' => 'غير نشط', 'en' => 'Inactive', 'de' => 'Inaktiv'],
            'policy_group' => 'standard', 'is_active' => false,
        ]);

        $this->getJson('/api/v1/meta/countries')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.iso2', 'SY');
    }

    public function test_meta_regions_returns_only_active_regions_for_active_country(): void
    {
        $country = Country::query()->create([
            'iso2' => 'SY', 'iso3' => 'SYR',
            'name' => ['ar' => 'سوريا', 'en' => 'Syria', 'de' => 'Syrien'],
            'policy_group' => 'syria', 'is_active' => true,
        ]);
        Region::query()->create([
            'country_id' => $country->id, 'type' => 'governorate', 'code' => 'SY-DI',
            'name' => ['ar' => 'دمشق', 'en' => 'Damascus', 'de' => 'Damaskus'],
            'is_active' => true, 'sort_order' => 1,
        ]);
        Region::query()->create([
            'country_id' => $country->id, 'type' => 'governorate', 'code' => 'SY-XX',
            'name' => ['ar' => 'غير نشط', 'en' => 'Inactive', 'de' => 'Inaktiv'],
            'is_active' => false, 'sort_order' => 2,
        ]);

        $this->getJson("/api/v1/meta/countries/{$country->id}/regions")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'SY-DI');
    }

    public function test_meta_languages_lists_only_active_languages(): void
    {
        Language::query()->create([
            'code' => 'ar', 'name' => ['ar' => 'العربية', 'en' => 'Arabic', 'de' => 'Arabisch'],
            'native_name' => 'العربية', 'direction' => 'rtl',
            'is_interface' => true, 'is_content' => true, 'is_active' => true, 'sort_order' => 1,
        ]);
        Language::query()->create([
            'code' => 'xx', 'name' => ['ar' => 'غير نشطة', 'en' => 'Inactive', 'de' => 'Inaktiv'],
            'native_name' => 'Inactive', 'direction' => 'ltr',
            'is_interface' => false, 'is_content' => false, 'is_active' => false, 'sort_order' => 2,
        ]);

        $this->getJson('/api/v1/meta/languages')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'ar');
    }

    public function test_admin_geo_routes_require_authentication(): void
    {
        $this->getJson('/api/v1/admin/countries')
            ->assertUnauthorized();

        $this->getJson('/api/v1/admin/regions')
            ->assertUnauthorized();

        $this->getJson('/api/v1/admin/region-policies')
            ->assertUnauthorized();
    }

    public function test_country_and_region_master_data_are_read_only_in_wave_one(): void
    {
        $this->postJson('/api/v1/admin/countries', [])
            ->assertStatus(405);

        $this->patchJson('/api/v1/admin/countries/1', [])
            ->assertStatus(405);

        $this->deleteJson('/api/v1/admin/countries/1')
            ->assertStatus(405);

        $this->postJson('/api/v1/admin/regions', [])
            ->assertStatus(405);

        $this->patchJson('/api/v1/admin/regions/1', [])
            ->assertStatus(405);

        $this->deleteJson('/api/v1/admin/regions/1')
            ->assertStatus(405);
    }

    public function test_meta_countries_filter_and_return_pagination_meta(): void
    {
        $this->getJson('/api/v1/meta/countries?q=__close05_no_match__&per_page=1')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 0)
            ->assertJsonStructure([
                'data',
                'links' => ['first', 'last', 'prev', 'next'],
                'meta' => ['current_page', 'last_page', 'per_page', 'total'],
            ]);
    }

    public function test_meta_regions_filter_and_return_pagination_meta(): void
    {
        Cache::flush();

        $country = Country::query()->create([
            'iso2' => 'XZ',
            'iso3' => 'XZZ',
            'name' => ['ar' => 'بلد اختبار', 'en' => 'Test Country', 'de' => 'Testland'],
            'policy_group' => 'standard',
            'is_active' => true,
        ]);

        foreach ([
            ['code' => 'XZ-A', 'sort_order' => 1],
            ['code' => 'XZ-B', 'sort_order' => 2],
        ] as $region) {
            Region::query()->create([
                'country_id' => $country->id,
                'type' => 'governorate',
                'code' => $region['code'],
                'name' => ['ar' => $region['code'], 'en' => $region['code'], 'de' => $region['code']],
                'is_active' => true,
                'sort_order' => $region['sort_order'],
            ]);
        }

        $this->getJson("/api/v1/meta/countries/{$country->id}/regions?type=governorate&per_page=1")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'governorate')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 2);
    }

    public function test_platform_admin_can_list_and_show_admin_countries_and_regions(): void
    {
        $country = Country::query()->create([
            'iso2' => 'QZ',
            'iso3' => 'QZZ',
            'name' => ['ar' => 'اختبار', 'en' => 'Testland'],
            'policy_group' => 'standard',
            'is_active' => true,
        ]);

        $parent = Region::query()->create([
            'country_id' => $country->getKey(),
            'type' => 'governorate',
            'code' => 'QZ-PARENT',
            'name' => ['ar' => 'محافظة', 'en' => 'Parent'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $region = Region::query()->create([
            'country_id' => $country->getKey(),
            'parent_id' => $parent->getKey(),
            'type' => 'district',
            'code' => 'QZ-CHILD',
            'name' => ['ar' => 'منطقة', 'en' => 'Child'],
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $admin = $this->userWithRole('platform_admin');
        $token = $this->loginAs($admin);

        $this->as($token)
            ->getJson('/api/v1/admin/countries?q=QZ&is_active=1&per_page=1')
            ->assertOk()
            ->assertJsonPath('data.0.iso2', 'QZ')
            ->assertJsonPath('meta.per_page', 1);

        $this->as($token)
            ->getJson('/api/v1/admin/countries/'.$country->getKey())
            ->assertOk();

        $this->as($token)
            ->getJson(
                '/api/v1/admin/regions?country_id='.$country->getKey()
                .'&parent_id='.$parent->getKey()
                .'&type=district&is_active=1&per_page=1'
            )
            ->assertOk()
            ->assertJsonPath('data.0.code', 'QZ-CHILD')
            ->assertJsonPath('meta.per_page', 1);

        $this->as($token)
            ->getJson('/api/v1/admin/regions/'.$region->getKey())
            ->assertOk();
    }

    public function test_meta_country_search_matches_translated_name(): void
    {
        Cache::flush();

        Country::query()->create([
            'iso2' => 'QY',
            'iso3' => 'QYY',
            'name' => ['ar' => 'بلاد اختبار', 'en' => 'Exampleland'],
            'policy_group' => 'standard',
            'is_active' => true,
        ]);

        $this->getJson('/api/v1/meta/countries?q=Exampleland&per_page=10')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.iso2', 'QY');
    }

    public function test_meta_regions_filter_by_parent_type_and_code(): void
    {
        Cache::flush();

        $country = Country::query()->create([
            'iso2' => 'QX',
            'iso3' => 'QXX',
            'name' => ['ar' => 'بلاد اختبار', 'en' => 'Region Testland'],
            'policy_group' => 'standard',
            'is_active' => true,
        ]);

        $parent = Region::query()->create([
            'country_id' => $country->getKey(),
            'type' => 'governorate',
            'code' => 'QX-PARENT',
            'name' => ['ar' => 'محافظة', 'en' => 'Parent'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        Region::query()->create([
            'country_id' => $country->getKey(),
            'parent_id' => $parent->getKey(),
            'type' => 'district',
            'code' => 'QX-CHILD',
            'name' => ['ar' => 'منطقة', 'en' => 'Child'],
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $this->getJson(
            '/api/v1/meta/countries/'.$country->getKey()
            .'/regions?type=district&parent_id='.$parent->getKey()
            .'&q=QX-CHILD&per_page=1'
        )
            ->assertOk()
            ->assertJsonPath('data.0.code', 'QX-CHILD')
            ->assertJsonPath('meta.total', 1);
    }

    public function test_meta_regions_returns_404_for_inactive_country(): void
    {
        $country = Country::query()->create([
            'iso2' => 'QW',
            'iso3' => 'QWW',
            'name' => ['ar' => 'غير نشطة', 'en' => 'Inactive'],
            'policy_group' => 'standard',
            'is_active' => false,
        ]);

        $this->getJson('/api/v1/meta/countries/'.$country->getKey().'/regions')
            ->assertNotFound();
    }

    public function test_geo_reference_cache_forget_methods_refresh_cached_data(): void
    {
        Cache::flush();

        $cache = app(GeoReferenceCache::class);

        $country = Country::query()->create([
            'iso2' => 'QV',
            'iso3' => 'QVV',
            'name' => ['ar' => 'بلاد ذاكرة', 'en' => 'Cache Testland'],
            'policy_group' => 'standard',
            'is_active' => true,
        ]);

        $cache->countries('en');

        Country::query()->create([
            'iso2' => 'QU',
            'iso3' => 'QUU',
            'name' => ['ar' => 'بلاد جديدة', 'en' => 'New Testland'],
            'policy_group' => 'standard',
            'is_active' => true,
        ]);

        $this->assertNotContains('QU', array_column($cache->countries('en'), 'iso2'));

        $cache->forgetCountries();

        $this->assertContains('QU', array_column($cache->countries('en'), 'iso2'));

        Region::query()->create([
            'country_id' => $country->getKey(),
            'type' => 'governorate',
            'code' => 'QV-ONE',
            'name' => ['ar' => 'أولى', 'en' => 'First'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $cache->regions($country, 'en');

        Region::query()->create([
            'country_id' => $country->getKey(),
            'type' => 'governorate',
            'code' => 'QV-TWO',
            'name' => ['ar' => 'ثانية', 'en' => 'Second'],
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $this->assertNotContains(
            'QV-TWO',
            array_column($cache->regions($country, 'en'), 'code')
        );

        $cache->forgetRegionsForCountry((int) $country->getKey());

        $this->assertContains(
            'QV-TWO',
            array_column($cache->regions($country, 'en'), 'code')
        );

        Cache::flush();
    }
}
