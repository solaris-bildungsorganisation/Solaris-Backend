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
    #[OA\Get(path: '/v1/admin/region-change-requests', operationId: 'adminRegionChangeRequestsIndex', tags: ['Admin Geo'], summary: 'عرض طلبات تغيير المنطقة ضمن النطاق', security: [['bearerAuth' => []]], responses: [new OA\Response(response: 200, description: 'قائمة الطلبات'), new OA\Response(response: 403, description: 'لا توجد صلاحية'), new OA\Response(response: 422, description: 'فلاتر غير صالحة')])]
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

    #[OA\Get(path: '/v1/admin/region-change-requests/{request}', operationId: 'adminRegionChangeRequestsShow', tags: ['Admin Geo'], summary: 'عرض تفاصيل طلب تغيير منطقة', security: [['bearerAuth' => []]], parameters: [new OA\Parameter(name: 'request', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 200, description: 'تفاصيل الطلب والمنطقة القديمة والجديدة'), new OA\Response(response: 403, description: 'لا توجد صلاحية'), new OA\Response(response: 404, description: 'الطلب غير موجود أو خارج النطاق')])]
    public function show(UserRegionChange $request)
    {
        $this->authorize('view', $request);

        return new UserRegionChangeResource($request->load([
            'user', 'oldCountry', 'oldRegion', 'newCountry', 'newRegion', 'requester', 'reviewer',
        ]));
    }

    #[OA\Patch(path: '/v1/admin/region-change-requests/{request}', operationId: 'adminRegionChangeRequestsReview', tags: ['Admin Geo'], summary: 'اعتماد أو رفض طلب تغيير منطقة', security: [['bearerAuth' => []]], parameters: [new OA\Parameter(name: 'request', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', required: ['decision'], properties: [new OA\Property(property: 'decision', type: 'string', enum: ['approve', 'reject']), new OA\Property(property: 'notes', type: 'string', nullable: true)])), responses: [new OA\Response(response: 200, description: 'تمت مراجعة الطلب'), new OA\Response(response: 403, description: 'لا يمكن مراجعة الطلب أو لا توجد صلاحية'), new OA\Response(response: 404, description: 'الطلب غير موجود أو خارج النطاق'), new OA\Response(response: 422, description: 'القرار أو الملاحظات غير صالحة')])]
    public function update(
        ReviewRegionChangeRequest $formRequest,
        UserRegionChange $request,
        RegionChangeRequestService $service,
    ) {
        $change = $service->review($formRequest->user(), $request, $formRequest->validated());

        return new UserRegionChangeResource($change);
    }
}
