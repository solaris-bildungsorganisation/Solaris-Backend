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
    #[OA\Get(
        path: '/v1/me/region-change-requests',
        operationId: 'meRegionChangeRequestsIndex',
        tags: ['Profile - Region Change Requests'],
        summary: 'عرض طلبات تغيير المنطقة الخاصة بي',
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'طلبات المستخدم فقط', content: new OA\JsonContent(example: [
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
                'links' => ['first' => 'http://localhost/api/v1/me/region-change-requests?page=1'],
                'meta' => ['current_page' => 1, 'per_page' => 20, 'total' => 1],
            ])),
            new OA\Response(response: 401, description: 'غير مصادق'),
            new OA\Response(response: 403, description: 'لا توجد صلاحية region_changes.create_own'),
        ]
    )]
    public function index(Request $request)
    {
        abort_unless($request->user()->can('create', UserRegionChange::class), 403);

        $changes = $request->user()->regionChanges()
            ->with(['oldCountry', 'oldRegion', 'newCountry', 'newRegion'])
            ->latest()
            ->paginate(20);

        return UserRegionChangeResource::collection($changes);
    }

    #[OA\Post(
        path: '/v1/me/region-change-requests',
        operationId: 'meRegionChangeRequestsStore',
        tags: ['Profile - Region Change Requests'],
        summary: 'طلب تغيير الدولة والمنطقة',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                type: 'object',
                required: ['new_country_id', 'new_region_id', 'reason'],
                properties: [
                    new OA\Property(property: 'new_country_id', type: 'integer', example: 1),
                    new OA\Property(property: 'new_region_id', type: 'integer', example: 3),
                    new OA\Property(property: 'reason', type: 'string', maxLength: 2000, example: 'انتقلت إلى منطقة أخرى'),
                ],
                example: ['new_country_id' => 1, 'new_region_id' => 3, 'reason' => 'انتقلت إلى منطقة أخرى'],
            ),
        ),
        responses: [
            new OA\Response(response: 201, description: 'تم إنشاء طلب تغيير بحالة pending', content: new OA\JsonContent(example: [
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
            new OA\Response(response: 403, description: 'لا توجد صلاحية region_changes.create_own'),
            new OA\Response(response: 422, description: 'الدولة والمنطقة غير متطابقتين أو يوجد طلب قيد المراجعة'),
        ],
    )]
    public function store(StoreRegionChangeRequest $request, RegionChangeRequestService $service)
    {
        $change = $service->create($request->user(), $request->validated());

        return (new UserRegionChangeResource($change))->response()->setStatusCode(201);
    }
}
