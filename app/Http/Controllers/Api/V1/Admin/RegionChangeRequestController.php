<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Geo\ReviewRegionChangeRequest;
use App\Http\Resources\UserRegionChangeResource;
use App\Models\UserRegionChange;
use App\Policies\ScopeGuard;
use App\Services\RegionChangeRequestService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

class RegionChangeRequestController extends Controller
{
    #[OA\Get(
        path: '/v1/admin/region-change-requests',
        operationId: 'adminRegionChangeRequestsIndex',
        tags: ['Admin Geo'],
        summary: 'عرض طلبات تغيير المنطقة ضمن النطاق',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', enum: ['pending', 'approved', 'rejected', 'applied'], example: 'pending')),
            new OA\Parameter(name: 'country_id', in: 'query', schema: new OA\Schema(type: 'integer', example: 1)),
            new OA\Parameter(name: 'region_id', in: 'query', schema: new OA\Schema(type: 'integer', example: 3)),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, example: 20)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'طلبات ضمن نطاق صلاحية المراجع فقط', content: new OA\JsonContent(example: [
                'data' => [[
                    'uuid' => '2d1f6c4a-4c87-4a46-86c6-e8b7b68aaf44',
                    'old_country_id' => 1,
                    'old_region_id' => 2,
                    'new_country_id' => 1,
                    'new_region_id' => 3,
                    'reason' => 'انتقلت إلى منطقة أخرى',
                    'status' => 'pending',
                    'reviewed_at' => null,
                ]],
                'links' => ['first' => 'http://localhost/api/v1/admin/region-change-requests?page=1'],
                'meta' => ['current_page' => 1, 'per_page' => 20, 'total' => 1],
            ])),
            new OA\Response(response: 401, description: 'غير مصادق'),
            new OA\Response(response: 403, description: 'لا توجد صلاحية users.change_region'),
            new OA\Response(response: 422, description: 'فلاتر غير صالحة'),
        ],
    )]
    public function index(Request $request)
    {
        $this->authorize('viewAny', UserRegionChange::class);
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['pending', 'approved', 'rejected', 'applied'])],
            'country_id' => ['sometimes', 'integer', 'exists:countries,id'],
            'region_id' => ['sometimes', 'integer', 'exists:regions,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = ScopeGuard::visibleTo(
            UserRegionChange::query()->with(['user', 'oldCountry', 'oldRegion', 'newCountry', 'newRegion']),
            $request->user(),
            'users.change_region',
        );

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['country_id'])) {
            $query->where(fn ($q) => $q->where('old_country_id', $filters['country_id'])
                ->orWhere('new_country_id', $filters['country_id']));
        }
        if (isset($filters['region_id'])) {
            $query->where(fn ($q) => $q->where('old_region_id', $filters['region_id'])
                ->orWhere('new_region_id', $filters['region_id']));
        }

        return UserRegionChangeResource::collection(
            $query->latest()->paginate($filters['per_page'] ?? 20),
        );
    }

    #[OA\Get(
        path: '/v1/admin/region-change-requests/{request}',
        operationId: 'adminRegionChangeRequestsShow',
        tags: ['Admin Geo'],
        summary: 'عرض تفاصيل طلب تغيير منطقة',
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'request', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid', example: '2d1f6c4a-4c87-4a46-86c6-e8b7b68aaf44'))],
        responses: [
            new OA\Response(response: 200, description: 'تفاصيل الطلب والمنطقة القديمة والجديدة', content: new OA\JsonContent(example: [
                'data' => [
                    'uuid' => '2d1f6c4a-4c87-4a46-86c6-e8b7b68aaf44',
                    'old_country_id' => 1,
                    'old_region_id' => 2,
                    'new_country_id' => 1,
                    'new_region_id' => 3,
                    'reason' => 'انتقلت إلى منطقة أخرى',
                    'status' => 'pending',
                    'reviewed_at' => null,
                ],
            ])),
            new OA\Response(response: 401, description: 'غير مصادق'),
            new OA\Response(response: 403, description: 'لا توجد صلاحية users.change_region'),
            new OA\Response(response: 404, description: 'الطلب غير موجود أو خارج النطاق'),
        ],
    )]
    public function show(UserRegionChange $request)
    {
        $this->authorize('view', $request);

        return new UserRegionChangeResource($request->load([
            'user', 'oldCountry', 'oldRegion', 'newCountry', 'newRegion', 'requester', 'reviewer',
        ]));
    }

    #[OA\Patch(
        path: '/v1/admin/region-change-requests/{request}',
        operationId: 'adminRegionChangeRequestsReview',
        tags: ['Admin Geo'],
        summary: 'اعتماد أو رفض طلب تغيير منطقة',
        description: 'عند القرار approve تُطبّق المنطقة الجديدة ويُسجّل region_change.applied؛ الرفض يتطلب notes ويُسجّل region_change.rejected. لا يسمح بمراجعة المراجع لطلبه.',
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'request', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid', example: '2d1f6c4a-4c87-4a46-86c6-e8b7b68aaf44'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                type: 'object',
                required: ['decision'],
                properties: [
                    new OA\Property(property: 'decision', type: 'string', enum: ['approve', 'reject'], example: 'approve'),
                    new OA\Property(property: 'notes', type: 'string', nullable: true, maxLength: 2000, example: 'تم التحقق من المستندات'),
                ],
                example: ['decision' => 'approve', 'notes' => 'تم التحقق من المستندات'],
            ),
        ),
        responses: [
            new OA\Response(response: 200, description: 'تم تطبيق المنطقة أو رفض الطلب وتسجيل المراجع', content: new OA\JsonContent(example: [
                'data' => [
                    'uuid' => '2d1f6c4a-4c87-4a46-86c6-e8b7b68aaf44',
                    'old_country_id' => 1,
                    'old_region_id' => 2,
                    'new_country_id' => 1,
                    'new_region_id' => 3,
                    'reason' => 'انتقلت إلى منطقة أخرى',
                    'status' => 'applied',
                    'reviewed_at' => '2026-01-15T10:30:00Z',
                ],
            ])),
            new OA\Response(response: 401, description: 'غير مصادق'),
            new OA\Response(response: 403, description: 'لا يمكن مراجعة الطلب ذاتيًا أو لا توجد صلاحية ضمن النطاق'),
            new OA\Response(response: 404, description: 'الطلب غير موجود أو خارج النطاق'),
            new OA\Response(response: 422, description: 'القرار أو الملاحظات غير صالحة، أو تمت مراجعة الطلب مسبقًا'),
        ],
    )]
    public function update(
        ReviewRegionChangeRequest $formRequest,
        UserRegionChange $request,
        RegionChangeRequestService $service,
    ) {
        $change = $service->review($formRequest->user(), $request, $formRequest->validated());

        return new UserRegionChangeResource($change);
    }
}
