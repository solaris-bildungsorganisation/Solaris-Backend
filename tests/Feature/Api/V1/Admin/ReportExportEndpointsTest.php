<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Models\ReportExport;
use App\Models\User;
use App\ReportExportStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class ReportExportEndpointsTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    private const BASE = '/api/v1/admin/report-exports';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedRbac();
        config(['solaris.mfa.mode' => 'warn']);
    }

    private function makeExport(User $owner, array $attrs = []): ReportExport
    {
        $export = ReportExport::create([
            'user_id' => $owner->getKey(),
            'report_key' => 'users',
            'format' => 'csv',
            'filters' => [],
        ]);

        if ($attrs !== []) {
            $export->forceFill($attrs)->save();
        }

        return $export->refresh();
    }

    public function test_index_lists_only_my_exports(): void
    {
        $admin = $this->userWithRole('platform_admin');
        $other = $this->userWithRole('platform_admin');
        $this->makeExport($admin);
        $this->makeExport($other);

        $this->withToken($this->loginAs($admin))->getJson(self::BASE)
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_index_denied_without_permission(): void
    {
        $this->withToken($this->loginAs(User::factory()->create()))
            ->getJson(self::BASE)
            ->assertForbidden();
    }

    public function test_index_denied_without_token(): void
    {
        $this->getJson(self::BASE)->assertUnauthorized();
    }

    public function test_show_owner_allowed(): void
    {
        $admin = $this->userWithRole('platform_admin');
        $export = $this->makeExport($admin);

        $this->withToken($this->loginAs($admin))
            ->getJson(self::BASE.'/'.$export->uuid)
            ->assertOk();
    }

    public function test_show_other_user_returns_404(): void
    {
        $admin = $this->userWithRole('platform_admin');
        $other = $this->userWithRole('platform_admin');
        $export = $this->makeExport($other);

        $this->withToken($this->loginAs($admin))
            ->getJson(self::BASE.'/'.$export->uuid)
            ->assertNotFound();
    }

    public function test_show_denied_without_token(): void
    {
        $admin = $this->userWithRole('platform_admin');
        $export = $this->makeExport($admin);

        $this->getJson(self::BASE.'/'.$export->uuid)->assertUnauthorized();
    }

    public function test_download_completed_file_allowed(): void
    {
        Storage::fake('local');
        $admin = $this->userWithRole('platform_admin');
        Storage::disk('local')->put('exports/test.csv', "id\n1\n");
        $export = $this->makeExport($admin, [
            'status' => ReportExportStatus::Completed->value,
            'file_path' => 'exports/test.csv',
        ]);

        $this->withToken($this->loginAs($admin))
            ->get(self::BASE.'/'.$export->uuid.'/download')
            ->assertOk();
    }

    public function test_download_other_user_returns_404(): void
    {
        Storage::fake('local');
        $admin = $this->userWithRole('platform_admin');
        $other = $this->userWithRole('platform_admin');
        Storage::disk('local')->put('exports/test.csv', "id\n1\n");
        $export = $this->makeExport($other, [
            'status' => ReportExportStatus::Completed->value,
            'file_path' => 'exports/test.csv',
        ]);

        $this->withToken($this->loginAs($admin))
            ->get(self::BASE.'/'.$export->uuid.'/download')
            ->assertNotFound();
    }

    public function test_download_not_completed_returns_404(): void
    {
        $admin = $this->userWithRole('platform_admin');
        $export = $this->makeExport($admin);

        $this->withToken($this->loginAs($admin))
            ->get(self::BASE.'/'.$export->uuid.'/download')
            ->assertNotFound();
    }

    public function test_download_deleted_file_returns_404(): void
    {
        Storage::fake('local');
        $admin = $this->userWithRole('platform_admin');
        $export = $this->makeExport($admin, [
            'status' => ReportExportStatus::Completed->value,
            'file_path' => 'exports/missing.csv',
        ]);

        $this->withToken($this->loginAs($admin))
            ->get(self::BASE.'/'.$export->uuid.'/download')
            ->assertNotFound();
    }

    public function test_download_denied_without_token(): void
    {
        $admin = $this->userWithRole('platform_admin');
        $export = $this->makeExport($admin);

        $this->getJson(self::BASE.'/'.$export->uuid.'/download')->assertUnauthorized();
    }
}
