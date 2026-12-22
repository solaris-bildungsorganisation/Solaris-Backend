<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

/**
 * ONB-02 — حالة النظام للمسؤولين:
 * GET /api/v1/admin/system/status (dashboard.view) —
 * العزل بين الفحوصات، تدهور الحالة دون فشل الطلب، وحماية القيم الحساسة.
 */
class SystemStatusTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    // ───────────── helpers ─────────────

    /** مسؤول منصة بنطاق عام وسياق إدارة + توكن بجلسة فعّالة. */
    private function adminToken(): string
    {
        return $this->loginAs($this->userWithRole('platform_admin'), null, 'administration');
    }

    public function test_guest_gets_401(): void
    {
        $this->getJson('/api/v1/admin/system/status')->assertUnauthorized();
    }

    public function test_user_without_permission_gets_403(): void
    {
        $token = $this->loginAs($this->userWithRole('learner'));

        $this->withToken($token)
            ->getJson('/api/v1/admin/system/status')
            ->assertForbidden();
    }

    public function test_admin_gets_the_full_system_status(): void
    {
        $token = $this->adminToken();

        $response = $this->withToken($token)
            ->getJson('/api/v1/admin/system/status')
            ->assertOk();

        $response
            ->assertJsonPath('data.status', 'ok')
            ->assertJsonPath('data.checks.database.status', 'ok')
            ->assertJsonPath('data.checks.cache.status', 'ok')
            ->assertJsonPath('data.checks.queues.status', 'ok')
            ->assertJsonPath('data.checks.queues.pending', ['default' => 0, 'notifications' => 0, 'reports' => 0])
            ->assertJsonPath('data.checks.failed_jobs.status', 'ok')
            ->assertJsonPath('data.checks.failed_jobs.count', 0)
            ->assertJsonStructure([
                'data' => [
                    'status',
                    'checks' => [
                        'database' => ['status', 'latency_ms'],
                        'cache' => ['status'],
                        'queues' => ['status', 'pending' => ['default', 'notifications', 'reports']],
                        'failed_jobs' => ['status', 'count'],
                    ],
                    'application' => ['version', 'environment', 'time'],
                ],
            ]);

        $this->assertIsInt($response->json('data.checks.database.latency_ms'));
        $this->assertSame(app()->environment(), $response->json('data.application.environment'));
    }

    public function test_cache_failure_degrades_the_status_but_response_stays_200(): void
    {
        $token = $this->adminToken();

        Cache::shouldReceive('put')->andThrow(new RuntimeException('Redis connection refused.'));

        $this->withToken($token)
            ->getJson('/api/v1/admin/system/status')
            ->assertOk()
            ->assertJsonPath('data.status', 'degraded')
            ->assertJsonPath('data.checks.cache.status', 'down')
            // بقية الفحوصات لم تتأثر بعزل الأخطاء داخل الخدمة:
            ->assertJsonPath('data.checks.database.status', 'ok')
            ->assertJsonPath('data.checks.queues.status', 'ok')
            ->assertJsonPath('data.checks.failed_jobs.status', 'ok');
    }

    public function test_response_never_exposes_values_from_env(): void
    {
        $token = $this->adminToken();

        $content = $this->withToken($token)
            ->getJson('/api/v1/admin/system/status')
            ->getContent();

        // القيم الحساسة من إعدادات التطبيق (المصدر .env) يجب ألا تظهر في الرد.
        $secrets = array_filter([
            config('app.key'),
            config('database.connections.'.config('database.default').'.database'),
            config('database.connections.'.config('database.default').'.username'),
            config('database.connections.'.config('database.default').'.password'),
            config('mail.mailers.smtp.username'),
            config('mail.mailers.smtp.password'),
        ]);

        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString(
                (string) $secret,
                $content,
                'قيمة حساسة من إعدادات التطبيق ظهرت في رد حالة النظام.'
            );
        }
    }
}
