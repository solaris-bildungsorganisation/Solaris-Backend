<?php

namespace Tests\Feature\Api\V1\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Concerns\InteractsWithRbac;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithRbac;

    public function test_guest_cannot_access_audit_logs(): void
    {
        $response = $this->getJson('/api/v1/admin/audit-logs');

        $response->assertUnauthorized();
    }
    public function test_platform_admin_can_view_audit_logs(): void
    {
        $this->seedRbac();

        $admin = $this->userWithRole('platform_admin');
        $token = $this->loginAs($admin, $this->globalScope(), 'administration');

        $response = $this->withToken($token)->getJson(
            '/api/v1/admin/audit-logs'
        );

        $response->assertOk();
    }
    public function test_platform_admin_can_filter_and_paginate_audit_logs(): void
    {
        $this->seedRbac();

        $admin = $this->userWithRole('platform_admin');
        $token = $this->loginAs($admin, $this->globalScope(), 'administration');

        activity('close04-test')
            ->causedBy($admin)
            ->log('close04_test_event');

        $response = $this->withToken($token)->getJson(
            '/api/v1/admin/audit-logs?log_name=close04-test&per_page=5'
        );

        $response->assertOk()
            ->assertJsonPath('per_page', 5)
            ->assertJsonFragment([
                'description' => 'close04_test_event',
            ]);

        $log = $response->json('data.0');

        $this->assertArrayNotHasKey('ip_address', $log);
        $this->assertArrayNotHasKey('user_agent', $log);
    }
    public function test_platform_admin_can_view_audit_log_details(): void
    {
        $this->seedRbac();

        $admin = $this->userWithRole('platform_admin');
        $token = $this->loginAs($admin, $this->globalScope(), 'administration');

        $activity = activity('close04-details')
            ->causedBy($admin)
            ->log('close04_details_event');

        $response = $this->withToken($token)->getJson(
            "/api/v1/admin/audit-logs/{$activity->id}"
        );

        $response->assertOk()
            ->assertJsonPath('description', 'close04_details_event');

        $this->assertArrayNotHasKey('ip_address', $response->json());
        $this->assertArrayNotHasKey('user_agent', $response->json());
    }
}
