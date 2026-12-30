<?php

namespace App\Http\Controllers\Api\V1\Org;

use App\Http\Controllers\Controller;
use App\Models\AccessScope;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Notifications\NotificationService;
use App\Services\Rbac\RoleAssignmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

class OrganizationInvitationController extends Controller
{
    public function __construct(
        private readonly NotificationService $notificationService,
        private readonly RoleAssignmentService $roleAssignmentService,
    ) {
    }

    /**
     * Create a new organization invitation.
     */
    #[OA\Post(
        path: 'api/v1/organizations/{organization}/invitations',
        tags: ['Organizations - Invitations'],
        summary: 'إنشاء دعوة جديدة للانضمام إلى المؤسسة',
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
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['membership_type'],
                properties: [
                    new OA\Property(
                        property: 'email',
                        type: 'string',
                        format: 'email',
                        nullable: true,
                        example: 'ahmed@example.com'
                    ),
                    new OA\Property(
                        property: 'phone',
                        type: 'string',
                        nullable: true,
                        example: '+963912345678'
                    ),
                    new OA\Property(
                        property: 'membership_type',
                        type: 'string',
                        example: 'member'
                    ),
                    new OA\Property(
                        property: 'role_id',
                        type: 'integer',
                        nullable: true,
                        example: 3
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'تم إنشاء الدعوة بنجاح'),
            new OA\Response(response: 401, description: 'غير مصادق عليه'),
            new OA\Response(response: 403, description: 'غير مسموح بإنشاء دعوات'),
            new OA\Response(response: 404, description: 'المؤسسة غير موجودة'),
            new OA\Response(response: 422, description: 'بيانات غير صالحة أو توجد دعوة معلّقة مسبقاً'),
        ]
    )]

    public function store(Request $request, Organization $organization)
    {
        Gate::authorize(
            'create',
            [OrganizationMembership::class, $organization]
        );

        $data = $request->validate([
            'email' => ['nullable', 'email', 'required_without:phone'],
            'phone' => ['nullable', 'string', 'max:30', 'required_without:email'],
            'membership_type' => ['required', 'string', 'max:50'],
            'role_id' => ['nullable', 'integer', 'exists:roles,id'],
        ]);

        $email = isset($data['email'])
            ? strtolower(trim($data['email']))
            : null;

        $phone = isset($data['phone'])
            ? trim($data['phone'])
            : null;

        // Prevent duplicate pending invitations.
        $duplicate = OrganizationInvitation::query()
            ->where('organization_id', $organization->id)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->where(function ($query) use ($email, $phone) {
                if ($email) {
                    $query->where('email', $email);
                } else {
                    $query->where('phone', $phone);
                }
            })
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'invitation' => [
                    'There is already a pending invitation for this recipient.',
                ],
            ]);
        }

        // Find the recipient account.
        $recipientQuery = User::query();

        if ($email) {
            $recipientQuery->whereRaw('LOWER(email) = ?', [$email]);
        } else {
            $recipientQuery->where('phone', $phone);
        }

        $recipient = $recipientQuery->first();

        if (!$recipient) {
            throw ValidationException::withMessages([
                'recipient' => [
                    'The invitation recipient must have an existing account.',
                ],
            ]);
        }

        // Generate a random token. Only its hash is stored.
        $rawToken = Str::random(64);

        $invitation = DB::transaction(function () use (
            $organization,
            $request,
            $data,
            $email,
            $phone,
            $rawToken
        ) {
            $invitation = OrganizationInvitation::create([
                'organization_id' => $organization->id,
                'email' => $email,
                'phone' => $phone,
                'membership_type' => $data['membership_type'],
                'role_id' => $data['role_id'] ?? null,
                'token_hash' => hash('sha256', $rawToken),
                'invited_by' => $request->user()->id,
                'expires_at' => now()->addDays(
                    (int) config('solaris.invitation_ttl_days', 7)
                ),
            ]);

            activity('org')
                ->causedBy($request->user())
                ->performedOn($invitation)
                ->withProperties([
                    'organization_id' => $organization->id,
                    'email' => $email,
                    'phone' => $phone,
                ])
                ->log('Organization invitation created');

            return $invitation;
        });

        // Send invitation notification.
        $this->notificationService->send(
            $recipient,
            'org.invitation',
            [
                'organization_name' => $organization->name,
                'inviter_name' => $request->user()->name,
                'membership_type' => $invitation->membership_type,
            ],
            ['secret' => $rawToken]
        );

        return response()->json([
            'message' => 'Invitation created successfully.',
            'data' => $invitation,
        ], 201);
    }

    /**
     * List organization invitations.
     */
    #[OA\Get(
        path: 'api/v1/organizations/{organization}/invitations',
        tags: ['Organizations - Invitations'],
        summary: 'عرض قائمة دعوات المؤسسة',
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
                description: 'تصفية الدعوات حسب الحالة',
                schema: new OA\Schema(
                    type: 'string',
                    enum: ['pending', 'accepted', 'expired', 'revoked'],
                    example: 'pending'
                )
            ),
            new OA\Parameter(
                name: 'page',
                in: 'query',
                required: false,
                description: 'رقم الصفحة (20 دعوة لكل صفحة)',
                schema: new OA\Schema(type: 'integer', example: 1)
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'تم جلب قائمة الدعوات بنجاح'),
            new OA\Response(response: 401, description: 'غير مصادق عليه'),
            new OA\Response(response: 403, description: 'غير مسموح بعرض الدعوات'),
            new OA\Response(response: 404, description: 'المؤسسة غير موجودة'),
            new OA\Response(response: 422, description: 'قيمة الحالة غير صالحة'),
        ]
    )]
    public function index(Request $request, Organization $organization)
    {
        Gate::authorize(
            'viewAny',
            [OrganizationMembership::class, $organization]
        );

        $request->validate([
            'status' => [
                'nullable',
                'in:pending,accepted,expired,revoked',
            ],
        ]);

        $query = OrganizationInvitation::query()
            ->where('organization_id', $organization->id)
            ->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        return response()->json([
            'data' => $query->paginate(20),
        ]);
    }

    /**
     * Revoke an invitation.
     */
    #[OA\Delete(
        path: 'api/v1/organizations/{organization}/invitations/{invitation}',
        tags: ['Organizations - Invitations'],
        summary: 'إلغاء دعوة للانضمام إلى المؤسسة',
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
                name: 'invitation',
                in: 'path',
                required: true,
                description: 'معرّف الدعوة',
                schema: new OA\Schema(type: 'integer', example: 5)
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'تم إلغاء الدعوة بنجاح'),
            new OA\Response(response: 401, description: 'غير مصادق عليه'),
            new OA\Response(response: 403, description: 'غير مسموح بإلغاء الدعوة'),
            new OA\Response(response: 404, description: 'الدعوة أو المؤسسة غير موجودة'),
            new OA\Response(response: 422, description: 'لا يمكن إلغاء دعوة ليست معلّقة'),
        ]
    )]
    public function destroy(
        Request $request,
        Organization $organization,
        OrganizationInvitation $invitation
    ) {
        Gate::authorize(
            'create',
            [OrganizationMembership::class, $organization]
        );

        abort_unless(
            (int) $invitation->organization_id === (int) $organization->id,
            404
        );

        DB::transaction(function () use ($request, $invitation) {
            $invitation = OrganizationInvitation::query()
                ->whereKey($invitation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($invitation->status !== 'pending') {
                throw ValidationException::withMessages([
                    'invitation' => [
                        'Only pending invitations can be revoked.',
                    ],
                ]);
            }

            $invitation->status = 'revoked';
            $invitation->save();

            activity('org')
                ->causedBy($request->user())
                ->performedOn($invitation)
                ->log('Organization invitation revoked');
        });

        return response()->json([
            'message' => 'Invitation revoked successfully.',
        ]);
    }

    /**
     * Public invitation preview.
     */
    #[OA\Get(
        path: 'api/v1/invitations/{token}',
        tags: ['Organizations - Invitations'],
        summary: 'معاينة دعوة الانضمام إلى المؤسسة',
        parameters: [
            new OA\Parameter(
                name: 'token',
                in: 'path',
                required: true,
                description: 'رمز الدعوة',
                schema: new OA\Schema(
                    type: 'string',
                    minLength: 64,
                    maxLength: 64,
                    example: 'abcdefghijklmnopqrstuvwxyz123456ABCDEFGHIJKLMNOPQRSTUVWXYZ7890'
                )
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'تم عرض تفاصيل الدعوة بنجاح'),
            new OA\Response(response: 404, description: 'الدعوة غير موجودة'),
            new OA\Response(response: 410, description: 'الدعوة منتهية الصلاحية أو لم تعد متاحة'),
        ]
    )]
    public function show(string $token)
    {
        $invitation = OrganizationInvitation::query()
            ->with('organization:id,name')
            ->where('token_hash', hash('sha256', $token))
            ->first();

        if (!$invitation) {
            return response()->json([
                'message' => 'Invitation not found.',
            ], 404);
        }

        if ($invitation->status !== 'pending') {
            return response()->json([
                'message' => 'This invitation is no longer available.',
            ], 410);
        }

        if ($invitation->expires_at->isPast()) {
            $invitation->status = 'expired';
            $invitation->save();

            return response()->json([
                'message' => 'This invitation has expired.',
            ], 410);
        }

        return response()->json([
            'data' => [
                'organization_name' => $invitation->organization->name,
                'membership_type' => $invitation->membership_type,
            ],
        ]);
    }
    /**
     * Accept an organization invitation.
     */
    #[OA\Post(
        path: 'api/v1/invitations/accept',
        tags: ['Organizations - Invitations'],
        summary: 'قبول دعوة الانضمام إلى المؤسسة',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['token'],
                properties: [
                    new OA\Property(
                        property: 'token',
                        type: 'string',
                        minLength: 64,
                        maxLength: 64,
                        example: 'abcdefghijklmnopqrstuvwxyz123456ABCDEFGHIJKLMNOPQRSTUVWXYZ7890'
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'تم قبول الدعوة وإنشاء العضوية بنجاح'),
            new OA\Response(response: 401, description: 'غير مصادق عليه'),
            new OA\Response(response: 410, description: 'الدعوة منتهية الصلاحية'),
            new OA\Response(response: 422, description: 'رمز غير صالح أو البريد أو الهاتف لا يطابق بيانات الدعوة أو الدعوة غير معلّقة'),
        ]
    )]
    public function accept(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'size:64'],
        ]);

        $user = $request->user();

        $result = DB::transaction(function () use ($data, $user) {
            $invitation = OrganizationInvitation::query()
                ->where('token_hash', hash('sha256', $data['token']))
                ->lockForUpdate()
                ->first();

            if (!$invitation) {
                throw ValidationException::withMessages([
                    'token' => ['Invalid invitation token.'],
                ]);
            }

            if ($invitation->status !== 'pending') {
                throw ValidationException::withMessages([
                    'token' => ['This invitation is no longer pending.'],
                ]);
            }

            // Mark expired invitations before returning an error.
            if ($invitation->expires_at->isPast()) {
                $invitation->status = 'expired';
                $invitation->save();

                return ['expired' => true];
            }

            // Verify recipient email or phone.
            if ($invitation->email) {
                $emailMatches = strtolower((string) $user->email)
                    === strtolower($invitation->email);

                if (!$emailMatches) {
                    throw ValidationException::withMessages([
                        'token' => [
                            'This invitation belongs to a different email address.',
                        ],
                    ]);
                }
            } elseif ($invitation->phone) {
                if ((string) $user->phone !== (string) $invitation->phone) {
                    throw ValidationException::withMessages([
                        'token' => [
                            'This invitation belongs to a different phone number.',
                        ],
                    ]);
                }
            }

            // Prevent duplicate active memberships.
            $existingMembership = OrganizationMembership::query()
                ->where('organization_id', $invitation->organization_id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($existingMembership?->status === 'active') {
                throw ValidationException::withMessages([
                    'token' => [
                        'You are already an active member of this organization.',
                    ],
                ]);
            }

            if ($existingMembership?->status === 'suspended') {
                throw ValidationException::withMessages([
                    'token' => [
                        'Your membership in this organization is suspended.',
                    ],
                ]);
            }

            // Create membership only after invitation acceptance.
            // N-6: an ended membership is reused, because (organization_id, user_id) is unique.
            $membership = $existingMembership ?? new OrganizationMembership([
                'organization_id' => $invitation->organization_id,
                'user_id' => $user->id,
            ]);

            $membership->fill([
                'membership_type' => $invitation->membership_type,
                'status' => 'active',
                'joined_at' => now(),
                'left_at' => null,
                'added_by' => $invitation->invited_by,
            ])->save();

            // Assign the optional role through RoleAssignmentService.
            if ($invitation->role_id) {
                $invitation->loadMissing([
                    'inviter',
                    'role',
                    'organization',
                ]);

                if (!$invitation->inviter || !$invitation->role) {
                    throw ValidationException::withMessages([
                        'role_id' => [
                            'The inviter or invited role is no longer available.',
                        ],
                    ]);
                }

                $scope = AccessScope::forOrganization(
                    $invitation->organization
                );

                $this->roleAssignmentService->assign(
                    $invitation->inviter,
                    $user,
                    $invitation->role,
                    $scope,
                    'Accepted organization invitation'
                );
            }
            // Mark invitation as accepted.
            $invitation->forceFill([
                'status' => 'accepted',
                'accepted_by' => $user->id,
                'accepted_at' => now(),
            ])->save();

            activity('org')
                ->causedBy($user)
                ->performedOn($invitation)
                ->withProperties([
                    'organization_id' => $invitation->organization_id,
                    'membership_id' => $membership->id,
                ])
                ->log('Organization invitation accepted');

            return [
                'expired' => false,
                'membership' => $membership,
            ];
        });

        if ($result['expired']) {
            return response()->json([
                'message' => 'This invitation has expired.',
            ], 410);
        }

        return response()->json([
            'message' => 'Invitation accepted successfully.',
            'data' => [
                'membership' => $result['membership'],
            ],
        ]);
    }
}
