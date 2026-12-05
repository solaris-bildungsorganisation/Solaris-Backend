<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Models\AccountTypeRequest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithRbac;
use Tests\TestCase;

class AccountTypeRequestReviewTest extends TestCase
{
    use InteractsWithRbac;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedRbac();
    }

    private function actAs(User $user): User
    {
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    public function test_admin_list_requires_authentication(): void
    {
        $this->getJson('/api/v1/admin/account-type-requests')
            ->assertUnauthorized();
    }

    public function test_authorized_reviewer_can_list_and_view_request(): void
    {
        $this->actAs($this->userWithRole('platform_admin'));

        $subject = User::factory()->create();
        $request = $this->pendingRequest($subject);

        $this->getJson('/api/v1/admin/account-type-requests')
            ->assertOk()
            ->assertJsonFragment(['uuid' => $request->uuid]);

        $this->getJson('/api/v1/admin/account-type-requests/'.$request->uuid)
            ->assertOk()
            ->assertJsonPath('data.uuid', $request->uuid);
    }

    public function test_start_review_moves_pending_to_under_review_and_rejects_repeat(): void
    {
        $this->actAs($this->userWithRole('platform_admin'));

        $request = $this->pendingRequest(User::factory()->create());

        $this->postJson('/api/v1/admin/account-type-requests/'.$request->uuid.'/start-review')
            ->assertOk()
            ->assertJsonPath('data.status', 'under_review');

        $this->postJson('/api/v1/admin/account-type-requests/'.$request->uuid.'/start-review')
            ->assertUnprocessable();
    }

    public function test_reject_requires_review_note_and_records_reviewer(): void
    {
        $reviewer = $this->actAs($this->userWithRole('platform_admin'));

        $request = $this->pendingRequest(
            User::factory()->create(),
            'under_review'
        );

        $url = '/api/v1/admin/account-type-requests/'.$request->uuid.'/decide';

        $this->postJson($url, ['decision' => 'reject'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('review_note');

        $this->postJson($url, [
            'decision' => 'reject',
            'review_note' => 'The request does not meet the documented criteria.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.review.reviewed_by', $reviewer->getKey());
    }

    public function test_approval_assigns_role_in_granted_scope_and_activates_context(): void
    {
        $reviewer = $this->actAs($this->userWithRole('platform_admin'));

        $subject = User::factory()->create();

        $request = $this->pendingRequest($subject, 'under_review');

        $role = Role::query()
            ->where('name', 'mentor')
            ->whereNull('scope_id')
            ->firstOrFail();

        $this->postJson('/api/v1/admin/account-type-requests/'.$request->uuid.'/decide', [
            'decision' => 'approve',
            'review_note' => 'Verified.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseHas('account_type_requests', [
            'id' => $request->getKey(),
            'status' => 'approved',
            'reviewed_by' => $reviewer->getKey(),
            'granted_scope_id' => $this->globalScope()->getKey(),
        ]);

        $this->assertDatabaseHas('model_has_roles', [
            'role_id' => $role->getKey(),
            'model_id' => $subject->getKey(),
            'scope_id' => $this->globalScope()->getKey(),
            'granted_by' => $reviewer->getKey(),
        ]);

        $this->assertDatabaseHas('user_contexts', [
            'user_id' => $subject->getKey(),
            'context_id' => $role->context_id,
            'status' => 'active',
        ]);
    }

    public function test_user_cannot_review_own_request(): void
    {
        // يملك المستخدم صلاحية المراجعة؛ لذلك يُفترض أن يكون الرفض بسبب منع المراجعة الذاتية.
        $subject = $this->userWithRole('platform_admin');

        $this->actAs($subject);

        $request = $this->pendingRequest($subject, 'under_review');

        $this->postJson('/api/v1/admin/account-type-requests/'.$request->uuid.'/decide', [
            'decision' => 'reject',
            'review_note' => 'Not allowed.',
        ])
            ->assertForbidden();
    }

    public function test_decision_is_rejected_unless_request_is_under_review(): void
    {
        $this->actAs($this->userWithRole('platform_admin'));

        $request = $this->pendingRequest(
            User::factory()->create(),
            'pending'
        );

        $this->postJson('/api/v1/admin/account-type-requests/'.$request->uuid.'/decide', [
            'decision' => 'reject',
            'review_note' => 'Does not qualify.',
        ])
            ->assertUnprocessable();

        $this->assertDatabaseHas('account_type_requests', [
            'id' => $request->getKey(),
            'status' => 'pending',
            'reviewed_by' => null,
        ]);
    }

    private function pendingRequest(
        User $user,
        string $status = 'pending'
    ): AccountTypeRequest {
        return AccountTypeRequest::factory()->create([
            'user_id' => $user->getKey(),
            'requested_role_id' => Role::query()
                ->where('name', 'mentor')
                ->whereNull('scope_id')
                ->value('id'),
            'organization_id' => null,
            'region_id' => null,
            'status' => $status,
        ]);
    }
}
