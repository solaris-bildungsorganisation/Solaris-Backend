<?php

namespace Tests\Feature\Api\V1\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;
use App\Models\AccessScope;
use App\Models\OrganizationInvitation;
use App\Models\User;
use App\Services\Notifications\NotificationService;

class AdminActionsAreAuditedTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithRbac;
    public function test_admin_user_creation_is_audited_with_actor_context_and_ip(): void
    {
        $this->seedRbac();

        $admin = $this->userWithRole('platform_admin');
        $scope = $this->globalScope();
        $token = $this->loginAs($admin, $scope, 'administration');
        $response = $this->withToken($token)
            ->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
            ->postJson('/api/v1/admin/users', [
            'first_name' => 'Audit',
            'last_name' => 'Test',
            'display_name' => 'Audit Test',
            'email' => 'audit-close04@example.com',
            'password' => 'TestPassword123!',
            'password_confirmation' => 'TestPassword123!',
        ]);

        $response->assertCreated();

        $log = \Spatie\Activitylog\Models\Activity::query()
            ->where('log_name', 'admin.users')
            ->where('description', 'تم إنشاء مستخدم جديد')
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame($admin->id, $log->causer_id);
        $this->assertNotNull($log->context_id);
        $this->assertSame('192.0.2.10', $log->properties['ip_address'] ?? null);
    }
    public function test_admin_user_update_is_audited_with_actor_context_and_ip(): void
    {
        $this->seedRbac();

        $admin = $this->userWithRole('platform_admin');
        $scope = $this->globalScope();
        $token = $this->loginAs($admin, $scope, 'administration');

        $user = User::factory()->create([
            'first_name' => 'Old',
            'last_name' => 'User',
        ]);

        $response = $this->withToken($token)
            ->withServerVariables(['REMOTE_ADDR' => '192.0.2.20'])
            ->putJson('/api/v1/admin/users/'.$user->uuid, [
                'first_name' => 'New',
            ]);

        $response->assertOk();

        $log = \Spatie\Activitylog\Models\Activity::query()
            ->where('log_name', 'admin.users')
            ->where('description', 'تم تعديل بيانات مستخدم')
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame($admin->id, $log->causer_id);
        $this->assertNotNull($log->context_id);
        $this->assertSame('192.0.2.20', $log->properties['ip_address'] ?? null);
    }
    public function test_admin_user_status_change_is_audited_with_actor_context_and_ip(): void
    {
        $this->seedRbac();

        $admin = $this->userWithRole('platform_admin');
        $scope = $this->globalScope();
        $token = $this->loginAs($admin, $scope, 'administration');

        $user = User::factory()->create([
            'status' => 'active',
        ]);

        $response = $this->withToken($token)
            ->withServerVariables(['REMOTE_ADDR' => '192.0.2.30'])
            ->patchJson('/api/v1/admin/users/'.$user->uuid.'/status', [
                'status' => 'suspended',
                'reason' => 'Administrative review',
            ]);

        $response->assertOk();

        $log = \Spatie\Activitylog\Models\Activity::query()
            ->where('log_name', 'security')
            ->where('description', 'user.status_changed')
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame($admin->id, $log->causer_id);
        $this->assertNotNull($log->context_id);
        $this->assertSame('192.0.2.30', $log->properties['ip_address'] ?? null);
    }
    public function test_admin_user_restore_is_audited_with_actor_context_and_ip(): void
    {
        $this->seedRbac();

        $admin = $this->userWithRole('platform_admin');
        $scope = $this->globalScope();
        $token = $this->loginAs($admin, $scope, 'administration');

        $user = User::factory()->create();
        $user->delete();

        $response = $this->withToken($token)
            ->withServerVariables(['REMOTE_ADDR' => '192.0.2.40'])
            ->postJson('/api/v1/admin/users/'.$user->uuid.'/restore');

        $response->assertOk();

        $log = \Spatie\Activitylog\Models\Activity::query()
            ->where('log_name', 'security')
            ->where('description', 'user.restored')
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame($admin->id, $log->causer_id);
        $this->assertNotNull($log->context_id);
        $this->assertSame('192.0.2.40', $log->properties['ip_address'] ?? null);
    }

}
