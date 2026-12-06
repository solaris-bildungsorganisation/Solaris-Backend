<?php

namespace App\Services\Admin;

use App\Models\AccessScope;
use App\Models\AccountTypeRequest;
use App\Models\Organization;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use App\Services\Rbac\RoleAssignmentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountTypeRequestReviewService
{
    public function __construct(
        private readonly RoleAssignmentService $roleAssignments,
    ) {}

    public function startReview(AccountTypeRequest $request, User $reviewer): AccountTypeRequest
    {
        return DB::transaction(function () use ($request, $reviewer) {
            $locked = AccountTypeRequest::query()
                ->whereKey($request->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertNotSelfReview($locked, $reviewer);

            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages([
                    'status' => 'لا يمكن بدء المراجعة إلا للطلب pending.',
                ]);
            }

            $locked->status = 'under_review';
            $locked->save();

            $this->audit($reviewer, $locked, 'account_type_request_review_started', [
                'status_from' => 'pending',
                'status_to' => 'under_review',
            ]);

            return $locked->fresh(['user', 'requestedRole', 'organization', 'region', 'reviewer']);
        });
    }

    public function decide(
        AccountTypeRequest $request,
        string $decision,
        ?string $reviewNote,
        User $reviewer,
    ): AccountTypeRequest {
        if (! in_array($decision, ['approve', 'reject'], true)) {
            throw ValidationException::withMessages([
                'decision' => 'قيمة decision يجب أن تكون approve أو reject.',
            ]);
        }

        if ($decision === 'reject' && blank($reviewNote)) {
            throw ValidationException::withMessages([
                'review_note' => 'الملاحظة مطلوبة عند رفض الطلب.',
            ]);
        }

        $updated = DB::transaction(function () use ($request, $decision, $reviewNote, $reviewer) {
            $locked = AccountTypeRequest::query()
                ->whereKey($request->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertNotSelfReview($locked, $reviewer);

            if ($locked->status !== 'under_review') {
                throw ValidationException::withMessages([
                    'status' => 'يجب أن يكون الطلب under_review قبل إصدار القرار.',
                ]);
            }

            $oldStatus = $locked->status;
            $scope = null;
            $role = null;

            if ($decision === 'approve') {
                $role = Role::query()->whereKey($locked->requested_role_id)->lockForUpdate()->firstOrFail();
                $scope = $this->resolveGrantScope($locked, $role);

                // فحص مبكر لقاعدة D1. assign() يعيد التحقق من الصلاحية وMFA والرتبة والنطاق.
                if (! $this->roleAssignments->canGrant($reviewer, $role, $scope, 'roles.assign')) {
                    throw new AuthorizationException('لا تملك صلاحية إسناد هذا الدور ضمن النطاق المطلوب.');
                }

                $this->roleAssignments->assign(
                    $reviewer,
                    $locked->user()->firstOrFail(),
                    $role,
                    $scope,
                    'Approved account type request '.$locked->uuid,
                );

                $locked->granted_scope_id = $scope->getKey();
                $locked->status = 'approved';
            } else {
                $locked->granted_scope_id = null;
                $locked->status = 'rejected';
            }

            $locked->reviewed_by = $reviewer->getKey();
            $locked->reviewed_at = now();
            $locked->review_note = $reviewNote;
            $locked->save();

            $this->audit($reviewer, $locked, 'account_type_request_'.$locked->status, [
                'request_uuid' => $locked->uuid,
                'decision' => $decision,
                'status_from' => $oldStatus,
                'status_to' => $locked->status,
                'role_id' => $role?->getKey(),
                'scope_id' => $scope?->getKey(),
            ]);

            return $locked->fresh(['user', 'requestedRole', 'organization', 'region', 'reviewer', 'grantedScope']);
        });

        // أرسل الإشعار بعد نجاح المعاملة. اربط هذا الموضع بتوقيع NotificationService الموجود فعليًا.
        DB::afterCommit(function () use ($updated, $decision) {
            $this->notifyDecision($updated, $decision);
        });

        return $updated;
    }

    private function resolveGrantScope(AccountTypeRequest $request, Role $role): AccessScope
    {
        if ($request->organization_id !== null && $role->allowsScope(AccessScope::TYPE_ORGANIZATION)) {
            $organization = Organization::query()->find($request->organization_id);
            if ($organization) {
                return AccessScope::forOrganization($organization);
            }
        }

        if ($request->region_id !== null && $role->allowsScope(AccessScope::TYPE_REGION)) {
            $region = Region::query()->find($request->region_id);
            if ($region) {
                return AccessScope::forRegion($region);
            }
        }

        if ($role->allowsScope(AccessScope::TYPE_GLOBAL)) {
            return AccessScope::global();
        }

        throw ValidationException::withMessages([
            'granted_scope_id' => 'لا يوجد نطاق صالح لهذا الدور وفق نطاق الطلب والقيود المسموحة للدور.',
        ]);
    }

    private function assertNotSelfReview(AccountTypeRequest $request, User $reviewer): void
    {
        if ((int) $request->user_id === (int) $reviewer->getKey()) {
            throw new AuthorizationException('لا يجوز للمستخدم مراجعة طلبه الشخصي.');
        }
    }

    /** @param array<string, mixed> $properties */
    private function audit(User $reviewer, AccountTypeRequest $request, string $event, array $properties): void
    {
        activity('rbac')
            ->causedBy($reviewer)
            ->performedOn($request)
            ->withProperties($properties)
            ->event($event)
            ->log($event);
    }

    private function notifyDecision(AccountTypeRequest $request, string $decision): void
    {
        // TODO دمج وحيد يجب مطابقته مع app/Services/.../NotificationService.php المحلي.
        // عقد الإشعار من التكليف: النوع account.type_request_decided؛ لا تضع بيانات حساسة في payload.
        // مثال توضيحي فقط، عدّل ترتيب/أسماء الوسائط بعد مراجعة توقيع الخدمة الفعلي:
        // NotificationService::send($request->user, 'account.type_request_decided', [
        //     'request_uuid' => $request->uuid,
        //     'decision' => $decision,
        //     'role' => $request->requestedRole?->name,
        // ]);
    }
}
