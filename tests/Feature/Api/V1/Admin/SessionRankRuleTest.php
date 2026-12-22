<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Models\User;
use Database\Seeders\Rbac\RbacCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class SessionRankRuleTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        config(['solaris.mfa.mode' => 'warn']);
    }

    public function test_platform_admin_cannot_revoke_sessions_of_super_admin(): void
    {
        $admin = $this->userWithRole('platform_admin');
        $super = $this->userWithRole(RbacCatalog::SUPER_ADMIN);

        $this->withToken($this->loginAs($admin))
            ->deleteJson("/api/v1/admin/users/{$super->uuid}/sessions", ['reason' => 'security incident'])
            ->assertForbidden();
    }

    public function test_platform_admin_cannot_view_sessions_of_super_admin(): void
    {
        $admin = $this->userWithRole('platform_admin');
        $super = $this->userWithRole(RbacCatalog::SUPER_ADMIN);

        $this->withToken($this->loginAs($admin))
            ->getJson("/api/v1/admin/users/{$super->uuid}/sessions")
            ->assertForbidden();
    }

    public function test_admin_cannot_revoke_own_sessions_through_admin_endpoint(): void
    {
        $admin = $this->userWithRole('platform_admin');

        $this->withToken($this->loginAs($admin))
            ->deleteJson("/api/v1/admin/users/{$admin->uuid}/sessions", ['reason' => 'security incident'])
            ->assertForbidden();
    }

    public function test_platform_admin_can_still_revoke_sessions_of_ordinary_user(): void
    {
        $admin = $this->userWithRole('platform_admin');
        $target = User::factory()->create();

        $this->withToken($this->loginAs($admin))
            ->deleteJson("/api/v1/admin/users/{$target->uuid}/sessions", ['reason' => 'security incident'])
            ->assertNoContent();
    }
}
