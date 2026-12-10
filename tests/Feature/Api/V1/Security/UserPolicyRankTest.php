<?php

namespace Tests\Feature\Api\V1\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

/**
 * R04-13 (audit run-1 F1) — UserPolicy::update enforces the rank rule like updateStatus:
 * an administrator cannot edit (e.g. the login e-mail/phone of) a user of equal or higher rank.
 * Checked at policy level because the /admin/users routes are not registered yet.
 */
class UserPolicyRankTest extends TestCase
{
    use InteractsWithRbac, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    public function test_platform_admin_cannot_update_a_super_admin(): void
    {
        $admin = $this->actAs($this->userWithRole('platform_admin'), null, 'administration');
        $super = $this->userWithRole('super_admin');

        $this->assertTrue(Gate::forUser($admin)->denies('update', $super));
    }

    public function test_platform_admin_cannot_update_another_platform_admin(): void
    {
        $admin = $this->actAs($this->userWithRole('platform_admin'), null, 'administration');
        $peer = $this->userWithRole('platform_admin');

        $this->assertTrue(Gate::forUser($admin)->denies('update', $peer));
    }

    public function test_platform_admin_can_update_a_lower_ranked_user(): void
    {
        $admin = $this->actAs($this->userWithRole('platform_admin'), null, 'administration');
        $learner = $this->userWithRole('learner');

        $this->assertTrue(Gate::forUser($admin)->allows('update', $learner));
    }

    public function test_super_admin_can_update_a_platform_admin(): void
    {
        $super = $this->actAs($this->userWithRole('super_admin'), null, 'administration');
        $admin = $this->userWithRole('platform_admin');

        $this->assertTrue(Gate::forUser($super)->allows('update', $admin));
    }

    public function test_admin_can_still_update_own_record(): void
    {
        $admin = $this->actAs($this->userWithRole('platform_admin'), null, 'administration');

        $this->assertTrue(Gate::forUser($admin)->allows('update', $admin));
    }

    public function test_user_without_permission_is_denied(): void
    {
        $learner = $this->actAs($this->userWithRole('learner'));
        $other = User::factory()->create();

        $this->assertTrue(Gate::forUser($learner)->denies('update', $other));
    }
}
