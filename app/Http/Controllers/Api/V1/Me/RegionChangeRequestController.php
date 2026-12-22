<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Http\Controllers\Controller;
use App\Http\Requests\Me\StoreRegionChangeRequest;
use App\Http\Resources\UserRegionChangeResource;
use App\Models\UserRegionChange;
use App\Services\RegionChangeRequestService;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

class RegionChangeRequestController extends Controller
{
    #[OA\Get(path: '/v1/me/region-change-requests', operationId: 'meRegionChangeRequestsIndex', tags: ['Profile - Region Change Requests'], summary: 'عرض طلبات تغيير المنطقة الخاصة بي', security: [['bearerAuth' => []]], responses: [new OA\Response(response: 200, description: 'طلبات المستخدم'), new OA\Response(response: 401, description: 'غير مصادق'), new OA\Response(response: 403, description: 'لا توجد صلاحية')])]
    public function index(Request $request)
    {
        abort_unless($request->user()->can('create', UserRegionChange::class), 403);

        $changes = $request->user()->regionChanges()
            ->with(['oldCountry', 'oldRegion', 'newCountry', 'newRegion'])
            ->latest()
            ->paginate(20);

        return UserRegionChangeResource::collection($changes);
    }

    #[OA\Post(path: '/v1/me/region-change-requests', operationId: 'meRegionChangeRequestsStore', tags: ['Profile - Region Change Requests'], summary: 'طلب تغيير الدولة والمنطقة', security: [['bearerAuth' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', required: ['new_country_id', 'new_region_id', 'reason'], properties: [new OA\Property(property: 'new_country_id', type: 'integer'), new OA\Property(property: 'new_region_id', type: 'integer'), new OA\Property(property: 'reason', type: 'string') ])), responses: [new OA\Response(response: 201, description: 'تم إنشاء الطلب'), new OA\Response(response: 403, description: 'لا توجد صلاحية'), new OA\Response(response: 422, description: 'البيانات غير صالحة أو يوجد طلب مفتوح')])]
    public function store(StoreRegionChangeRequest $request, RegionChangeRequestService $service)
    {
        $change = $service->create($request->user(), $request->validated());

        return (new UserRegionChangeResource($change))->response()->setStatusCode(201);
    }
}
