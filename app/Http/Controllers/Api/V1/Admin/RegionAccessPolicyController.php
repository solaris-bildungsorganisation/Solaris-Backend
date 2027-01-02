<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Geo\StoreRegionAccessPolicyRequest;
use App\Http\Requests\Admin\Geo\UpdateRegionAccessPolicyRequest;
use App\Http\Resources\RegionAccessPolicyResource;
use App\Models\RegionAccessPolicy;
use App\Policies\ScopeGuard;
use App\Services\RegionPolicyService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'StoreRegionAccessPolicyRequest',
    type: 'object',
    required: ['policy_key', 'value'],
    properties: [
        new OA\Property(
            property: 'policy_key',
            type: 'string',
            maxLength: 80,
            example: 'courses.free_access',
        ),
        new OA\Property(
            property: 'country_id',
            type: 'integer',
            nullable: true,
            example: null,
        ),
        new OA\Property(
            property: 'region_id',
            type: 'integer',
            nullable: true,
            example: null,
        ),
        new OA\Property(
            property: 'value',
            oneOf: [
                new OA\Schema(type: 'boolean'),
                new OA\Schema(type: 'integer'),
                new OA\Schema(type: 'number'),
                new OA\Schema(type: 'string'),
                new OA\Schema(
                    type: 'array',
                    items: new OA\Items,
                ),
                new OA\Schema(type: 'object', additionalProperties: true),
            ],
            example: true,
        ),
        new OA\Property(
            property: 'is_active',
            type: 'boolean',
            example: true,
        ),
        new OA\Property(
            property: 'effective_from',
            type: 'string',
            format: 'date-time',
            nullable: true,
        ),
        new OA\Property(
            property: 'effective_to',
            type: 'string',
            format: 'date-time',
            nullable: true,
        ),
    ],
    example: [
        'policy_key' => 'courses.free_access',
        'country_id' => null,
        'region_id' => null,
        'value' => true,
        'is_active' => true,
        'effective_from' => null,
        'effective_to' => null,
    ],
)]
#[OA\Schema(
    schema: 'UpdateRegionAccessPolicyRequest',
    type: 'object',
    properties: [
        new OA\Property(
            property: 'policy_key',
            type: 'string',
            maxLength: 80,
            example: 'courses.free_access',
        ),
        new OA\Property(
            property: 'country_id',
            type: 'integer',
            nullable: true,
        ),
        new OA\Property(
            property: 'region_id',
            type: 'integer',
            nullable: true,
        ),
        new OA\Property(
            property: 'value',
            oneOf: [
                new OA\Schema(type: 'boolean'),
                new OA\Schema(type: 'integer'),
                new OA\Schema(type: 'number'),
                new OA\Schema(type: 'string'),
                new OA\Schema(
                    type: 'array',
                    items: new OA\Items,
                ),
                new OA\Schema(type: 'object', additionalProperties: true),
            ],
            example: false,
        ),
        new OA\Property(
            property: 'is_active',
            type: 'boolean',
            example: false,
        ),
        new OA\Property(
            property: 'effective_from',
            type: 'string',
            format: 'date-time',
            nullable: true,
        ),
        new OA\Property(
            property: 'effective_to',
            type: 'string',
            format: 'date-time',
            nullable: true,
        ),
    ],
    example: ['is_active' => false],
)]
class RegionAccessPolicyController extends Controller
{
    #[OA\Get(
        path: '/v1/admin/region-policies',
        operationId: 'adminRegionPoliciesIndex',
        tags: ['Admin Geo'],
        summary: 'عرض سياسات المناطق ضمن النطاق المسموح',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(
                name: 'policy_key',
                in: 'query',
                required: false,
                schema: new OA\Schema(
                    type: 'string',
                    maxLength: 80,
                    example: 'courses.free_access',
                ),
            ),
            new OA\Parameter(
                name: 'country_id',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'integer', nullable: true),
            ),
            new OA\Parameter(
                name: 'region_id',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'integer', nullable: true),
            ),
            new OA\Parameter(
                name: 'is_active',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'boolean'),
            ),
            new OA\Parameter(
                name: 'per_page',
                in: 'query',
                required: false,
                schema: new OA\Schema(
                    type: 'integer',
                    minimum: 1,
                    maximum: 100,
                    default: 20,
                ),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'قائمة مرقمة بسياسات المناطق',
            ),
            new OA\Response(
                response: 401,
                description: 'غير مصادق',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 403,
                description: 'لا توجد صلاحية',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 422,
                description: 'فلاتر غير صالحة',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
        ],
    )]
    public function index(Request $request)
    {
        $this->authorize('viewAny', RegionAccessPolicy::class);

        $filters = $request->validate([
            'policy_key' => ['sometimes', 'string', 'max:80'],
            'country_id' => ['sometimes', 'nullable', 'integer', 'exists:countries,id'],
            'region_id' => ['sometimes', 'nullable', 'integer', 'exists:regions,id'],
            'is_active' => ['sometimes', Rule::in(['0', '1', 0, 1, true, false])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = ScopeGuard::visibleTo(
            RegionAccessPolicy::query()->with(['country', 'region']),
            $request->user(),
            'region_policies.view',
        );

        foreach (['policy_key', 'country_id', 'region_id'] as $field) {
            if (array_key_exists($field, $filters)) {
                $filters[$field] === null
                    ? $query->whereNull($field)
                    : $query->where($field, $filters[$field]);
            }
        }

        if (array_key_exists('is_active', $filters)) {
            $query->where(
                'is_active',
                filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN),
            );
        }

        return RegionAccessPolicyResource::collection(
            $query->orderBy('policy_key')->paginate($filters['per_page'] ?? 20),
        );
    }

    #[OA\Post(
        path: '/v1/admin/region-policies',
        operationId: 'adminRegionPoliciesStore',
        tags: ['Admin Geo'],
        summary: 'إنشاء سياسة منطقة',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                ref: '#/components/schemas/StoreRegionAccessPolicyRequest',
            ),
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'تم إنشاء السياسة',
            ),
            new OA\Response(
                response: 401,
                description: 'غير مصادق',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 403,
                description: 'الصلاحية أو شرط MFA غير متحقق',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 422,
                description: 'المدخلات أو النطاق غير صالح',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
        ],
    )]
    public function store(
        StoreRegionAccessPolicyRequest $request,
        RegionPolicyService $service,
    ) {
        return (new RegionAccessPolicyResource(
            $service->create($request->user(), $request->validated()),
        ))
            ->response()
            ->setStatusCode(201);
    }

    #[OA\Patch(
        path: '/v1/admin/region-policies/{policy}',
        operationId: 'adminRegionPoliciesUpdate',
        tags: ['Admin Geo'],
        summary: 'تعديل سياسة منطقة',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(
                name: 'policy',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                ref: '#/components/schemas/UpdateRegionAccessPolicyRequest',
            ),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'تم تعديل السياسة',
            ),
            new OA\Response(
                response: 401,
                description: 'غير مصادق',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 403,
                description: 'الصلاحية أو شرط MFA غير متحقق',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 404,
                description: 'السياسة غير موجودة أو خارج النطاق',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 422,
                description: 'المدخلات أو النطاق غير صالح',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
        ],
    )]
    public function update(
        UpdateRegionAccessPolicyRequest $request,
        RegionAccessPolicy $policy,
        RegionPolicyService $service,
    ) {
        return new RegionAccessPolicyResource(
            $service->update($request->user(), $policy, $request->validated()),
        );
    }

    #[OA\Delete(
        path: '/v1/admin/region-policies/{policy}',
        operationId: 'adminRegionPoliciesDestroy',
        tags: ['Admin Geo'],
        summary: 'حذف سياسة منطقة',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(
                name: 'policy',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'تم حذف السياسة',
            ),
            new OA\Response(
                response: 401,
                description: 'غير مصادق',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 403,
                description: 'لا توجد صلاحية',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 404,
                description: 'السياسة غير موجودة أو خارج النطاق',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
        ],
    )]
    public function destroy(
        RegionAccessPolicy $policy,
        RegionPolicyService $service,
    ) {
        $this->authorize('delete', $policy);
        $service->delete(request()->user(), $policy);

        return response()->json([
            'message' => 'تم حذف سياسة المنطقة.',
        ]);
    }
}
