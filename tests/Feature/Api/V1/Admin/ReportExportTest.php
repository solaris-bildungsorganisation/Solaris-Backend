<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Jobs\GenerateReportExport;
use App\Models\AccessScope;
use App\Models\Country;
use App\Models\ReportExport;
use App\Models\User;
use App\Reports\ReportRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class ReportExportTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedRbac();
        config(['solaris.mfa.mode' => 'warn']);
    }

    public function test_admin_can_request_users_export_and_job_is_queued(): void
    {
        Queue::fake();

        $admin = $this->userWithRole('platform_admin');

        $this->withToken($this->loginAs($admin))
            ->postJson('/api/v1/admin/report-exports', [
                'report_key' => 'users',
                'format' => 'csv',
            ])
            ->assertStatus(202)
            ->assertJsonPath('data.report_key', 'users')
            ->assertJsonPath('data.status', 'queued');

        Queue::assertPushed(GenerateReportExport::class);
    }

    public function test_user_without_permission_cannot_request_export(): void
    {
        Queue::fake();

        $learner = User::factory()->create();

        $this->withToken($this->loginAs($learner))
            ->postJson('/api/v1/admin/report-exports', [
                'report_key' => 'users',
                'format' => 'csv',
            ])
            ->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_unknown_report_key_is_rejected(): void
    {
        $admin = $this->userWithRole('platform_admin');

        $this->withToken($this->loginAs($admin))
            ->postJson('/api/v1/admin/report-exports', [
                'report_key' => 'unknown',
                'format' => 'csv',
            ])
            ->assertUnprocessable();
    }

    public function test_other_user_cannot_view_someone_elses_export(): void
    {
        $owner = $this->userWithRole('platform_admin');
        $other = $this->userWithRole('platform_admin');

        $export = ReportExport::create([
            'user_id' => $owner->id,
            'report_key' => 'users',
            'format' => 'csv',
            'filters' => [],
        ]);

        $this->withToken($this->loginAs($other))
            ->getJson('/api/v1/admin/report-exports/'.$export->uuid)
            ->assertNotFound();
    }

    public function test_job_generates_file_with_expected_columns(): void
    {
        $admin = $this->userWithRole('platform_admin');

        $export = ReportExport::create([
            'user_id' => $admin->id,
            'report_key' => 'users',
            'format' => 'csv',
            'filters' => [],
        ]);

        $this->actAs($admin);

        (new GenerateReportExport($export))->handle(app(ReportRegistry::class));

        $export->refresh();

        $this->assertSame('completed', $export->status);
        $this->assertGreaterThan(0, $export->row_count);
        $this->assertFileExists(Storage::disk('local')->path($export->file_path));

        Storage::disk('local')->delete($export->file_path);
    }

    public function test_organization_admin_cannot_export_users_report(): void
    {
        Queue::fake();

        $org = $this->makeOrganization();
        $scope = AccessScope::forOrganization($org);
        $orgAdmin = $this->userWithRole('organization_admin', $scope);

        $this->withToken($this->loginAs($orgAdmin, $scope))
            ->postJson('/api/v1/admin/report-exports', [
                'report_key' => 'users',
                'format' => 'csv',
            ])
            ->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_job_generates_organizations_report(): void
    {
        $admin = $this->userWithRole('platform_admin');
        $this->makeOrganization();

        $export = ReportExport::create([
            'user_id' => $admin->id,
            'report_key' => 'organizations',
            'format' => 'csv',
            'filters' => [],
        ]);

        $this->actAs($admin);

        (new GenerateReportExport($export))->handle(app(ReportRegistry::class));

        $export->refresh();

        $this->assertSame('completed', $export->status);
        $this->assertGreaterThan(0, $export->row_count);

        Storage::disk('local')->delete($export->file_path);
    }

    public function test_organizations_export_excludes_orgs_outside_admin_scope(): void
    {
        $this->markTestSkipped('Pending decision on passing scope to the queued job.');

        $syria = Country::create([
            'iso2' => 'SY',
            'name' => ['ar' => 'سوريا', 'en' => 'Syria'],
        ]);
        $jordan = Country::create([
            'iso2' => 'JO',
            'name' => ['ar' => 'الأردن', 'en' => 'Jordan'],
        ]);

        $scope = AccessScope::forCountry($syria);
        $admin = $this->userWithRole('program_officer', $scope, ['country_id' => $syria->id]);

        $this->makeOrganization($syria);
        $this->makeOrganization($jordan);

        $export = ReportExport::create([
            'user_id' => $admin->id,
            'report_key' => 'organizations',
            'format' => 'csv',
            'filters' => [],
        ]);

        $this->actAs($admin, $scope);
        (new GenerateReportExport($export))->handle(app(ReportRegistry::class));

        $export->refresh();

        $this->assertSame(1, $export->row_count);

        Storage::disk('local')->delete($export->file_path);
    }
}
