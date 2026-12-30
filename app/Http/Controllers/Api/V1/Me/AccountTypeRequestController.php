<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Http\Controllers\Controller;
use App\Http\Requests\Me\SubmitAccountTypeRequest;
use App\Http\Resources\AccountTypeRequestResource;
use App\Models\AccountTypeRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

class AccountTypeRequestController extends Controller
{
    #[OA\Get(
        path: '/v1/me/account-type-requests',
        tags: ['Profile - Account Type Requests'],
        summary: 'عرض طلبات المستخدم الحالية وحالتها',
        description: 'يعرض طلبات المستخدم الحالي مع إمكانية التصفية حسب الحالة وترقيم الصفحات.',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(
                name: 'status',
                in: 'query',
                required: false,
                schema: new OA\Schema(
                    type: 'string',
                    enum: ['pending', 'under_review', 'approved', 'rejected', 'cancelled']
                )
            ),
            new OA\Parameter(
                name: 'per_page',
                in: 'query',
                required: false,
                schema: new OA\Schema(
                    type: 'integer',
                    minimum: 1,
                    maximum: 100,
                    default: 15
                )
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'قائمة مرقمة بطلبات المستخدم',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [
                        new OA\Property(
                            property: 'success',
                            type: 'boolean',
                            example: true
                        ),
                        new OA\Property(
                            property: 'data',
                            type: 'array',
                            items: new OA\Items(
                                type: 'object',
                                properties: [
                                    new OA\Property(
                                        property: 'uuid',
                                        type: 'string',
                                        example: '550e8400-e29b-41d4-a716-446655440000'
                                    ),
                                    new OA\Property(
                                        property: 'status',
                                        type: 'string',
                                        enum: ['pending', 'under_review', 'approved', 'rejected', 'cancelled'],
                                        example: 'pending'
                                    ),
                                ]
                            )
                        ),
                        new OA\Property(
                            property: 'links',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'first', type: 'string', nullable: true),
                                new OA\Property(property: 'last', type: 'string', nullable: true),
                                new OA\Property(property: 'prev', type: 'string', nullable: true),
                                new OA\Property(property: 'next', type: 'string', nullable: true),
                            ]
                        ),
                        new OA\Property(
                            property: 'meta',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'current_page', type: 'integer', example: 1),
                                new OA\Property(property: 'last_page', type: 'integer', example: 3),
                                new OA\Property(property: 'per_page', type: 'integer', example: 15),
                                new OA\Property(property: 'total', type: 'integer', example: 42),
                            ]
                        ),
                    ],
                    example: [
                        'success' => true,
                        'data' => [],
                        'links' => [
                            'first' => 'https://example.test/api/v1/me/account-type-requests?page=1',
                            'last' => 'https://example.test/api/v1/me/account-type-requests?page=3',
                            'prev' => null,
                            'next' => 'https://example.test/api/v1/me/account-type-requests?page=2',
                        ],
                        'meta' => [
                            'current_page' => 1,
                            'last_page' => 3,
                            'per_page' => 15,
                            'total' => 42,
                        ],
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'غير مصرح'),
            new OA\Response(response: 403, description: 'لا يملك المستخدم صلاحية عرض طلباته'),
            new OA\Response(response: 422, description: 'قيمة فلتر أو ترقيم صفحات غير صالحة'),
        ]
    )]
    public function index(Request $request): AnonymousResourceCollection
    {
        abort_unless(
            $request->user()->can('account_type_requests.create_own'),
            403,
            'Unauthorized'
        );

        $filters = $request->validate([
            'status' => [
                'sometimes',
                Rule::in([
                    'pending',
                    'under_review',
                    'approved',
                    'rejected',
                    'cancelled',
                ]),
            ],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = $request->user()
            ->accountTypeRequests()
            ->with([
                'requestedRole',
                'organization',
                'region',
                'reviewer',
                'user',
            ])
            ->latest();

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return AccountTypeRequestResource::collection(
            $query->paginate((int) ($filters['per_page'] ?? 15))
        )->additional([
            'success' => true,
        ]);
    }

    #[OA\Post(
        path: '/v1/me/account-type-requests',
        tags: ['Profile - Account Type Requests'],
        summary: 'إرسال طلب جديد لنوع حساب',
        description: 'ينشئ طلبًا بحالة pending. يرفض طلبًا مفتوحًا مطابقًا للدور والنطاق نفسه.',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                type: 'object',
                required: ['requested_role_id', 'purpose'],
                properties: [
                    new OA\Property(
                        property: 'requested_role_id',
                        type: 'integer',
                        example: 12
                    ),
                    new OA\Property(
                        property: 'organization_id',
                        type: 'integer',
                        nullable: true,
                        example: 7
                    ),
                    new OA\Property(
                        property: 'region_id',
                        type: 'integer',
                        nullable: true,
                        example: 3
                    ),
                    new OA\Property(
                        property: 'purpose',
                        type: 'string',
                        maxLength: 5000,
                        example: 'أحتاج إلى هذا الدور لإدارة أنشطة المنظمة.'
                    ),
                    new OA\Property(
                        property: 'attachments',
                        type: 'array',
                        items: new OA\Items(type: 'string'),
                        example: ['documents/proof.pdf']
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'تم إنشاء الطلب'),
            new OA\Response(response: 401, description: 'غير مصرح'),
            new OA\Response(response: 403, description: 'لا يملك المستخدم صلاحية إنشاء طلب'),
            new OA\Response(response: 422, description: 'البيانات غير صالحة أو يوجد طلب مفتوح مطابق'),
        ]
    )]
    public function store(SubmitAccountTypeRequest $request): JsonResponse
    {
        $this->authorize('create', AccountTypeRequest::class);

        $user = $request->user();
        $data = $request->validated();

        $created = DB::transaction(function () use ($user, $data): AccountTypeRequest {
            // قفل سجل المستخدم يجعل فحص التكرار وإنشاء الطلب متسلسلين للمستخدم نفسه.
            $lockedUser = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $duplicateExists = $lockedUser->accountTypeRequests()
                ->open()
                ->where('requested_role_id', $data['requested_role_id'])
                ->where('organization_id', $data['organization_id'] ?? null)
                ->where('region_id', $data['region_id'] ?? null)
                ->exists();

            if ($duplicateExists) {
                throw ValidationException::withMessages([
                    'requested_role_id' => [
                        'لديك طلب مفتوح مسبقًا لهذا الدور والنطاق.',
                    ],
                ]);
            }

            $accountTypeRequest = new AccountTypeRequest;
            $accountTypeRequest->fill($data);
            $accountTypeRequest->user()->associate($lockedUser);
            $accountTypeRequest->forceFill([
                'status' => 'pending',
            ]);
            $accountTypeRequest->save();

            return $accountTypeRequest->load([
                'requestedRole',
                'organization',
                'region',
                'reviewer',
                'user',
            ]);
        });

        return response()->json([
            'success' => true,
            'data' => (new AccountTypeRequestResource($created))->resolve($request),
        ], 201);
    }

    #[OA\Delete(
        path: '/v1/me/account-type-requests/{uuid}',
        tags: ['Profile - Account Type Requests'],
        summary: 'إلغاء طلب ما زال pending فقط',
        description: 'يلغي طلب نوع الحساب إذا كان مملوكًا للمستخدم الحالي وما زال pending.',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(
                name: 'uuid',
                description: 'UUID الخاص بالطلب',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'تم إلغاء الطلب بنجاح'),
            new OA\Response(response: 401, description: 'غير مصرح'),
            new OA\Response(response: 403, description: 'لا يملك المستخدم صلاحية الإلغاء'),
            new OA\Response(response: 404, description: 'الطلب غير موجود أو لا يخص المستخدم'),
            new OA\Response(response: 422, description: 'الطلب لم يعد pending'),
        ]
    )]
    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $accountRequest = $request->user()
            ->accountTypeRequests()
            ->where('uuid', $uuid)
            ->firstOrFail();

        $this->authorize('delete', $accountRequest);

        if ($accountRequest->status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن إلغاء طلب لم يعد في حالة pending.',
            ], 422);
        }

        $accountRequest->delete();

        return response()->json([
            'success' => true,
            'message' => 'تم إلغاء طلب نوع الحساب.',
        ]);
    }
}
