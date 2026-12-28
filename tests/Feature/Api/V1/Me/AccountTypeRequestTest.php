<?php

namespace Tests\Feature\Api\V1\Me;

use App\Models\AccountTypeRequest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class AccountTypeRequestTest extends TestCase
{
    use InteractsWithRbac;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedRbac();
    }

    private function createRequestRecord(
        User $user,
        int $roleId,
        string $status
    ): AccountTypeRequest {
        $request = new AccountTypeRequest;

        $request->fill([
            'user_id' => $user->getKey(),
            'requested_role_id' => $roleId,
            'purpose' => 'اختبار عرض طلب نوع الحساب.',
            'attachments' => [],
        ]);

        $request->forceFill([
            'status' => $status,
        ]);

        $request->save();

        return $request;
    }

    public function test_submission_requires_authentication(): void
    {
        $this->postJson('/api/v1/me/account-type-requests', $this->payload())
            ->assertUnauthorized();
    }

    public function test_active_user_can_submit_account_type_request(): void
    {
        $user = $this->userWithRole('mentor');

        Sanctum::actingAs($user, ['*']);

        $payload = $this->payload();

        $this->postJson('/api/v1/me/account-type-requests', $payload)
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.purpose', $payload['purpose'])
            ->assertJsonPath(
                'data.requested_role.id',
                $payload['requested_role_id']
            );

        $this->assertDatabaseHas('account_type_requests', [
            'user_id' => $user->getKey(),
            'requested_role_id' => $payload['requested_role_id'],
            'organization_id' => null,
            'region_id' => null,
            'status' => 'pending',
            'purpose' => $payload['purpose'],
        ]);
    }

    public function test_duplicate_open_request_for_same_role_and_scope_is_rejected(): void
    {
        $user = $this->userWithRole('mentor');

        Sanctum::actingAs($user, ['*']);

        $payload = $this->payload();

        $this->postJson('/api/v1/me/account-type-requests', $payload)
            ->assertCreated();

        $this->postJson('/api/v1/me/account-type-requests', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('requested_role_id');

        $this->assertSame(
            1,
            AccountTypeRequest::query()
                ->where('user_id', $user->getKey())
                ->where('requested_role_id', $payload['requested_role_id'])
                ->whereNull('organization_id')
                ->whereNull('region_id')
                ->open()
                ->count()
        );
    }

    private function payload(): array
    {
        $roleId = Role::query()
            ->where('name', 'mentor')
            ->whereNull('scope_id')
            ->value('id');

        $this->assertNotNull($roleId, 'يجب أن ينشئ seedRbac دور mentor.');

        return [
            'requested_role_id' => (int) $roleId,
            'organization_id' => null,
            'region_id' => null,
            'purpose' => 'أحتاج إلى هذا الدور لتنفيذ مهامي.',
            'attachments' => [],
        ];
    }

    public function test_user_can_filter_and_paginate_only_own_account_type_requests(): void
    {
        $user = $this->userWithRole('mentor');
        $otherUser = $this->userWithRole('mentor');

        $roleIds = Role::query()
            ->whereNull('scope_id')
            ->orderBy('id')
            ->limit(3)
            ->pluck('id')
            ->all();

        $this->assertCount(3, $roleIds, 'يلزم توفر ثلاثة أدوار عامة على الأقل للاختبار.');

        $this->createRequestRecord($user, (int) $roleIds[0], 'pending');
        $this->createRequestRecord($user, (int) $roleIds[1], 'approved');
        $this->createRequestRecord($user, (int) $roleIds[2], 'approved');

        // طلب مستخدم آخر للتأكد من أن القائمة محصورة بالمستخدم الحالي.
        $this->createRequestRecord($otherUser, (int) $roleIds[0], 'approved');

        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/v1/me/account-type-requests?status=approved&per_page=1')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 2);

        $this->getJson('/api/v1/me/account-type-requests?status=pending&per_page=100')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1);
    }
}
