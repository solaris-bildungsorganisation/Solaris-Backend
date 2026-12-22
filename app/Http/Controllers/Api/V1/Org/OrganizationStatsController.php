<?php

namespace App\Http\Controllers\Api\V1\Org;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Policies\ScopeGuard;
use App\Services\Admin\DashboardService;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

class OrganizationStatsController extends Controller
{
    #[OA\Get(
        path: '/v1/organizations/{organization}/stats',
        operationId: 'organizationStats',
        tags: ['Organizations'],
        summary: 'إحصائيات المؤسسة ضمن نطاق المستخدم',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'organization', in: 'path', required: true, description: 'UUID المؤسسة', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'إحصائيات المؤسسة'),
            new OA\Response(response: 401, description: 'التوكن مفقود أو غير صالح'),
            new OA\Response(response: 403, description: 'لا يملك المستخدم صلاحية organization_reports.view'),
            new OA\Response(response: 404, description: 'المؤسسة خارج نطاق المستخدم أو غير موجودة'),
        ],
    )]
    public function __invoke(Request $request, Organization $organization, DashboardService $dashboardService)
    {
        $user = $request->user();
        ScopeGuard::authorize($user, 'organization_reports.view', $organization, 'organizations.view')->authorize();

        return response()->json([
            'data' => $dashboardService->organizationStats($user, $organization),
        ]);
    }
}
