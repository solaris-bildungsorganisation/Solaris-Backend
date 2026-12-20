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
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/AcceptLanguage'),
        ],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(
                response: 200,
                description: 'إحصائيات لوحة المتابعة',
                content: new OA\JsonContent(
                    required: ['data'],
                    properties: [
                        new OA\Property(
                            property: 'data',
                            type: 'object',
                            required: ['cards', 'generated_at'],
                            properties: [
                                new OA\Property(
                                    property: 'cards',
                                    type: 'array',
                                    items: new OA\Items(
                                        type: 'object',
                                        required: ['key', 'value', 'label'],
                                        properties: [
                                            new OA\Property(property: 'key', type: 'string', example: 'registrations_last_30_days'),
                                            new OA\Property(property: 'value', description: 'قيمة البطاقة (عدد صحيح أو مصفوفة تجميعية)', example: 12),
                                            new OA\Property(property: 'label', type: 'string', example: 'التسجيلات خلال آخر 30 يوماً'),
                                        ]
                                    )
                                ),
                                new OA\Property(property: 'generated_at', type: 'string', format: 'date-time', example: '2026-12-16T12:00:00+00:00'),
                            ]
                        ),
                    ],
                    example: [
                        'data' => [
                            'cards' => [
                                [
                                    'key' => 'users_by_status',
                                    'value' => ['active' => 15, 'suspended' => 2],
                                    'label' => 'المستخدمون حسب الحالة',
                                ],
                                [
                                    'key' => 'registrations_last_30_days',
                                    'value' => 8,
                                    'label' => 'التسجيلات خلال آخر 30 يوماً',
                                ],
                                [
                                    'key' => 'active_organizations',
                                    'value' => 3,
                                    'label' => 'المؤسسات النشطة',
                                ],
                                [
                                    'key' => 'pending_account_type_requests',
                                    'value' => 1,
                                    'label' => 'طلبات نوع الحساب المعلقة',
                                ],
                                [
                                    'key' => 'pending_region_change_requests',
                                    'value' => 0,
                                    'label' => 'طلبات تغيير المنطقة المعلقة',
                                ],
                                [
                                    'key' => 'registrations_last_7_days',
                                    'value' => 2,
                                    'label' => 'التسجيلات خلال آخر 7 أيام',
                                ],
                            ],
                            'generated_at' => '2026-12-16T12:00:00+00:00',
                        ],
                    ]
                )
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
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
