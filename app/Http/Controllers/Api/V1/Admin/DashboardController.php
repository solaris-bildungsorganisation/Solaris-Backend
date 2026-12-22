<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Policies\ScopeGuard;
use App\Services\Admin\DashboardService;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

class DashboardController extends Controller
{
    #[OA\Get(
        path: '/v1/admin/dashboard',
        operationId: 'adminDashboard',
        tags: ['Admin - Dashboard'],
        summary: 'لوحة متابعة المسؤول ضمن نطاق صلاحياته',
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'إحصائيات لوحة المتابعة'),
            new OA\Response(response: 401, description: 'التوكن مفقود أو غير صالح'),
            new OA\Response(response: 403, description: 'لا يملك المستخدم صلاحية dashboard.view'),
        ],
    )]
    public function __invoke(Request $request, DashboardService $dashboardService)
    {
        $user = $request->user();
        ScopeGuard::authorize($user, 'dashboard.view')->authorize();

        return response()->json([
            'data' => $dashboardService->adminDashboard($user),
        ]);
    }
}
