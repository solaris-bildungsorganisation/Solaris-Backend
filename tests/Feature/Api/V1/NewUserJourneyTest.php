<?php

namespace Tests\Feature\Api\V1;

use App\Models\Language;
use App\Models\User;
use Database\Seeders\Rbac\ContextSeeder;
use Database\Seeders\Rbac\PermissionSeeder;
use Database\Seeders\Rbac\RoleSeeder;
use Database\Seeders\Reference\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class NewUserJourneyTest extends TestCase
{
    use InteractsWithRbac;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            ContextSeeder::class,
            PermissionSeeder::class,
            RoleSeeder::class,
            LanguageSeeder::class,
        ]);
    }

    public function test_new_user_journey_register_login_language_and_admin_dashboard(): void
    {
        // 1. تسجيل مستخدم جديد عبر POST /api/v1/auth/register
        $registerResponse = $this->postJson('/api/v1/auth/register', [
            'first_name' => 'أحمد',
            'last_name' => 'محمد',
            'email' => 'newuser@example.com',
            'password' => 'StrongPassword123!',
            'password_confirmation' => 'StrongPassword123!',
        ]);

        $registerResponse->assertCreated();

        $user = User::query()
            ->where('email', 'newuser@example.com')
            ->firstOrFail();

        $this->assertSame('pending_verification', $user->status);


        // 2. تجاوز التفعيل داخل بيئة الاختبار فقط (بسبب غياب آلية التفعيل الذاتي في هذه المرحلة)
        $user->forceFill(['status' => 'active'])->save();

        // 3. تسجيل الدخول باستخدام المستخدم الجديد
        $loginResponse = $this->postJson('/api/v1/auth/login', [
            'identifier' => 'newuser@example.com',
            'password' => 'StrongPassword123!',
        ]);

        $loginResponse->assertOk()
            ->assertJsonStructure(['access_token']);

        $token = $loginResponse->json('access_token');

        // 4. اختيار لغة واجهة فعالة (مثل الإنجليزية) وتحديثها عبر PATCH /api/v1/me
        $englishLanguage = Language::query()->where('code', 'en')->firstOrFail();

        $updateLangResponse = $this->withToken($token)
            ->patchJson('/api/v1/me', [
                'interface_language_id' => $englishLanguage->id,
            ]);

        $updateLangResponse->assertOk()
            ->assertJsonPath('data.interface_language.code', 'en');

        // 5. التحقق من حفظ اللغة عبر GET /api/v1/me
        $meResponse = $this->withToken($token)
            ->getJson('/api/v1/me');

        $meResponse->assertOk()
            ->assertJsonPath('data.interface_language.code', 'en');

        // 6. استخدام حساب إداري منفصل لاختبار الوصول إلى لوحة المتابعة GET /api/v1/admin/dashboard
        $admin = $this->userWithRole('platform_admin');
        $adminToken = $this->loginAs($admin, null, 'administration');

        $dashboardResponse = $this->withToken($adminToken)
            ->getJson('/api/v1/admin/dashboard');

        $dashboardResponse->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'cards' => [['key', 'value', 'label']],
                    'generated_at',
                ],
            ]);

        $cards = $dashboardResponse->json('data.cards');
        $usersByStatusCard = collect($cards)->firstWhere('key', 'users_by_status');
        $registrationsCard = collect($cards)->firstWhere('key', 'registrations_last_30_days');

        $this->assertNotNull($usersByStatusCard);
        $this->assertNotNull($registrationsCard);
        $this->assertSame('active', $user->status);
        $this->assertTrue($user->created_at->between(now()->subDays(30), now()));

        $this->assertSame(
            User::query()->where('status', 'active')->count(),
            $usersByStatusCard['value']['active']
        );
        $this->assertSame(
            User::query()->whereBetween('created_at', [now()->subDays(30), now()])->count(),
            $registrationsCard['value']
        );
    }
}
