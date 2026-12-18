<?php

namespace App\Http\Controllers\Api\V1\Org;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Models\AccessScope;
use App\Models\Role;
use App\Services\Rbac\RoleAssignmentService;
use Illuminate\Support\Facades\Auth;
use OpenApi\Attributes as OA;

class OrganizationMemberController extends Controller
{
    public function __construct(
        private readonly RoleAssignmentService $roleAssignmentService
    ) {}

    #[OA\Get(
        path: 'api/v1/organizations/{organization}/members',
        tags: ['Organizations - Members'],
        summary: 'عرض قائمة أعضاء المؤسسة',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(
                name: 'organization',
                in: 'path',
                required: true,
                description: 'معرّف المؤسسة',
                schema: new OA\Schema(type: 'integer', example: 1)
            ),
            new OA\Parameter(
                name: 'status',
                in: 'query',
                required: false,
                description: 'تصفية حسب حالة العضوية',
                schema: new OA\Schema(type: 'string', example: 'active')
            ),
            new OA\Parameter(
                name: 'membership_type',
                in: 'query',
                required: false,
                description: 'تصفية حسب نوع العضوية',
                schema: new OA\Schema(
                    type: 'string',
                    enum: [
                        'member',
                        'staff',
                        'learner',
                        'instructor',
                        'employer_representative',
                        'partner_contact',
                        'volunteer',
                    ],
                    example: 'member'
                )
            ),
            new OA\Parameter(
                name: 'search',
                in: 'query',
                required: false,
                description: 'بحث بالاسم أو البريد الإلكتروني',
                schema: new OA\Schema(type: 'string', example: 'ahmed@example.com')
            ),
            new OA\Parameter(
                name: 'page',
                in: 'query',
                required: false,
                description: 'رقم الصفحة للترقيم (20 عنصر لكل صفحة)',
                schema: new OA\Schema(type: 'integer', example: 1)
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'نجاح؛ تم جلب قائمة الأعضاء مع الترقيم'),
            new OA\Response(response: 401, description: 'غير مصادق عليه'),
            new OA\Response(response: 403, description: 'غير مسموح بعرض أعضاء المؤسسة'),
            new OA\Response(response: 404, description: 'المؤسسة غير موجودة'),
        ]
    )]
    public function index(Request $request, Organization $organization)
    {
        $this->authorize('viewAny', [
            OrganizationMembership::class,
            $organization,
        ]);

        $query = OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->with('user');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('membership_type')) {
            $query->where(
                'membership_type',
                $request->input('membership_type')
            );
        }

        if ($request->filled('search')) {
            $search = $request->input('search');

            $query->whereHas('user', function ($userQuery) use ($search) {
                $userQuery->where(function ($q) use ($search) {
                    $q->where('name', 'ILIKE', "%{$search}%")
                        ->orWhere('email', 'ILIKE', "%{$search}%");
                });
            });
        }

        return response()->json(
            $query->orderByDesc('created_at')->paginate(20)
        );
    }
    #[OA\Patch(
        path: '/v1/organizations/{organization}/members/{membership}',
        tags: ['Organizations - Members'],
        summary: 'تعديل بيانات عضوية داخل المؤسسة',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(
                name: 'organization',
                in: 'path',
                required: true,
                description: 'معرّف المؤسسة',
                schema: new OA\Schema(type: 'integer', example: 1)
            ),
            new OA\Parameter(
                name: 'membership',
                in: 'path',
                required: true,
                description: 'معرّف العضوية',
                schema: new OA\Schema(type: 'integer', example: 10)
            ),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: [
                new OA\MediaType(
                    mediaType: 'application/json',
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            new OA\Property(
                                property: 'membership_type',
                                type: 'string',
                                enum: [
                                    'member',
                                    'staff',
                                    'learner',
                                    'instructor',
                                    'employer_representative',
                                    'partner_contact',
                                    'volunteer',
                                ],
                                example: 'instructor'
                            ),
                            new OA\Property(
                                property: 'title',
                                type: 'string',
                                nullable: true,
                                maxLength: 255,
                                description: 'المسمى الوظيفي أو الوصف داخل المؤسسة',
                                example: 'مدرب برمجة'
                            ),
                            new OA\Property(
                                property: 'status',
                                type: 'string',
                                enum: ['active', 'suspended'],
                                example: 'active'
                            ),
                        ]
                    )
                ),
            ]
        ),
        responses: [
            new OA\Response(response: 200, description: 'تم تعديل العضوية بنجاح'),
            new OA\Response(response: 401, description: 'غير مصادق عليه'),
            new OA\Response(response: 403, description: 'غير مسموح بتعديل العضوية أو لا تتبع للمؤسسة'),
            new OA\Response(response: 404, description: 'المؤسسة أو العضوية غير موجودة'),
            new OA\Response(response: 422, description: 'فشل التحقق من المدخلات'),
        ]
    )]
    public function update(
        Request $request,
        Organization $organization,
        OrganizationMembership $membership
    ) {
        $this->ensureMembershipBelongsToOrganization(
            $organization,
            $membership
        );

        $this->authorize('update', $membership);

        $validated = $request->validate([
            'membership_type' => [
                'sometimes',
                Rule::in([
                    'member',
                    'staff',
                    'learner',
                    'instructor',
                    'employer_representative',
                    'partner_contact',
                    'volunteer',
                ]),
            ],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => [
                'sometimes',
                Rule::in(['active', 'suspended']),
            ],
        ]);

        DB::transaction(function () use ($membership, $validated) {
            // N-6: العضوية المنتهية (left/removed) لا تُعاد بالتعديل، بل بدعوة يقبلها صاحبها.
            $currentStatus = OrganizationMembership::query()
                ->whereKey($membership->getKey())
                ->lockForUpdate()
                ->value('status');

            if (isset($validated['status']) && in_array($currentStatus, OrganizationMembership::ENDED_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'status' => ['لا يمكن تغيير حالة عضوية منتهية. أرسل دعوة جديدة.'],
                ]);
            }

            $membership->update($validated);
            activity('org')
                ->performedOn($membership)
                ->causedBy(auth()->user())
                ->withProperties([
                    'changes' => $validated,
                    'organization_id' => $membership->organization_id,
                    'user_id' => $membership->user_id,
                ])
                ->log('Organization membership updated');
        });

        return response()->json([
            'message' => 'تم تعديل العضوية بنجاح.',
            'membership' => $membership->fresh()->load('user'),
        ]);
    }

    #[OA\Delete(
        path: '/v1/organizations/{organization}/members/{membership}',
        tags: ['Organizations - Members'],
        summary: 'إزالة عضو من المؤسسة وسحب أدواره',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(
                name: 'organization',
                in: 'path',
                required: true,
                description: 'معرّف المؤسسة',
                schema: new OA\Schema(type: 'integer', example: 1)
            ),
            new OA\Parameter(
                name: 'membership',
                in: 'path',
                required: true,
                description: 'معرّف العضوية',
                schema: new OA\Schema(type: 'integer', example: 10)
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'تمت إزالة العضو وسحب أدواره بنجاح'),
            new OA\Response(response: 401, description: 'غير مصادق عليه'),
            new OA\Response(response: 403, description: 'غير مسموح بإزالة العضو أو العضوية لا تتبع للمؤسسة'),
            new OA\Response(response: 404, description: 'المؤسسة أو العضوية غير موجودة'),
            new OA\Response(response: 422, description: 'لا يمكن إزالة آخر مسؤول للمؤسسة'),
        ]
    )]
    public function destroy(
        Organization $organization,
        OrganizationMembership $membership
    ) {
        $this->ensureMembershipBelongsToOrganization(
            $organization,
            $membership
        );

        $this->authorize('delete', $membership);

        $this->ensureNotLastAdmin($organization, $membership);

        DB::transaction(function () use ($membership) {
            $this->revokeOrganizationRoles($membership);

            $membership->update([
                'status' => 'removed',
                'left_at' => now(),
            ]);

            activity('org')
                ->causedBy(auth()->user())
                ->performedOn($membership)
                ->log('Organization member removed');
        });

        return response()->json([
            'message' => 'تمت إزالة العضو وسحب أدواره بنجاح.',
        ]);
    }

    #[OA\Post(
        path: '/v1/organizations/{organization}/leave',
        tags: ['Organizations - Members'],
        summary: 'مغادرة المؤسسة من قبل العضو الحالي وسحب أدواره',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(
                name: 'organization',
                in: 'path',
                required: true,
                description: 'معرّف المؤسسة',
                schema: new OA\Schema(type: 'integer', example: 1)
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'تمت مغادرة المؤسسة وسحب الأدوار بنجاح'),
            new OA\Response(response: 401, description: 'غير مصادق عليه'),
            new OA\Response(response: 404, description: 'المؤسسة أو العضوية النشطة غير موجودة'),
            new OA\Response(response: 422, description: 'لا يمكن إزالة آخر مسؤول للمؤسسة'),
        ]
    )]
    public function leave(Organization $organization)
    {
        $membership = OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', auth()->id())
            ->where('status', 'active')
            ->firstOrFail();

        $this->ensureNotLastAdmin($organization, $membership);

        DB::transaction(function () use ($membership) {
            $this->revokeOrganizationRoles($membership);
            $membership->update([
                'status' => 'left',
                'left_at' => now(),
            ]);

            activity('org')
                ->causedBy(auth()->user())
                ->performedOn($membership)
                ->log('Organization member left');
        });

        return response()->json([
            'message' => 'تمت مغادرة المؤسسة وسحب الأدوار بنجاح.',
        ]);
    }

    private function removeMembership(
        OrganizationMembership $membership
    ): void {
        $membership->update([
            'status' => 'removed',
            'left_at' => now(),
        ]);

        activity('org')
            ->performedOn($membership)
            ->causedBy(auth()->user())
            ->withProperties([
                'organization_id' => $membership->organization_id,
                'user_id' => $membership->user_id,
            ])
            ->log('Organization membership removed');
    }

    private function revokeOrganizationRoles(
        OrganizationMembership $membership
    ): void {
        $user = $membership->user;

        $scope = AccessScope::query()
            ->where('type', AccessScope::TYPE_ORGANIZATION)
            ->where('organization_id', $membership->organization_id)
            ->firstOrFail();

        $table = config('permission.table_names');
        $morphKey = config('permission.column_names.model_morph_key');

        $roleIds = DB::table($table['model_has_roles'])
            ->where('model_type', $user->getMorphClass())
            ->where($morphKey, $user->getKey())
            ->where('scope_id', $scope->getKey())
            ->pluck('role_id');

        $roles = Role::query()->whereIn('id', $roleIds)->get();

        foreach ($roles as $role) {
            $this->roleAssignmentService->revoke(
                Auth::user(),
                $user,
                $role,
                $scope,
                'Organization membership ended'
            );
        }
    }

    private function ensureNotLastAdmin(
        Organization $organization,
        OrganizationMembership $membership
    ): void {
        $scope = AccessScope::query()
            ->where('type', AccessScope::TYPE_ORGANIZATION)
            ->where('organization_id', $organization->id)
            ->firstOrFail();

        $adminRole = Role::query()
            ->where('name', 'organization_admin')
            ->where('guard_name', 'web')
            ->firstOrFail();

        $table = config('permission.table_names');
        $morphKey = config('permission.column_names.model_morph_key');

        $adminCount = DB::table($table['model_has_roles'])
            ->where('role_id', $adminRole->id)
            ->where('scope_id', $scope->id)
            ->where('model_type', (new \App\Models\User())->getMorphClass())
            ->whereIn(
                $morphKey,
                OrganizationMembership::query()
                    ->where('organization_id', $organization->id)
                    ->where('status', 'active')
                    ->pluck('user_id')
            )
            ->distinct()
            ->count($morphKey);

        $isAdmin = DB::table($table['model_has_roles'])
            ->where('role_id', $adminRole->id)
            ->where('scope_id', $scope->id)
            ->where($morphKey, $membership->user_id)
            ->exists();

        if ($isAdmin && $adminCount <= 1) {
            abort(422, 'لا يمكن إزالة آخر مسؤول للمؤسسة.');
        }
    }
    private function ensureMembershipBelongsToOrganization(
        Organization $organization,
        OrganizationMembership $membership
    ): void {
        if ((int) $membership->organization_id !== (int) $organization->id) {
            abort(404, 'هذه العضوية لا تتبع للمؤسسة المطلوبة.');
        }
    }
}
