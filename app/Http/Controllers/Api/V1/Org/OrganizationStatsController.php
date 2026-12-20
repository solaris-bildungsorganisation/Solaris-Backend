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
            new OA\Response(
                response: 200,
                description: 'إحصائيات المؤسسة',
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
                                            new OA\Property(property: 'key', type: 'string', example: 'members_joined_last_30_days'),
                                            new OA\Property(property: 'value', description: 'قيمة الإحصائية أو مصفوفة التجميعات', example: 12),
                                            new OA\Property(property: 'label', type: 'string', example: 'الأعضاء المنضمون خلال آخر 30 يوماً'),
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
                                    'key' => 'members_by_type',
                                    'value' => ['admin' => 2, 'learner' => 45],
                                    'label' => 'أعضاء حسب النوع',
                                ],
                                [
                                    'key' => 'members_by_status',
                                    'value' => ['active' => 45, 'suspended' => 2],
                                    'label' => 'أعضاء حسب الحالة',
                                ],
                                [
                                    'key' => 'members_joined_last_30_days',
                                    'value' => 12,
                                    'label' => 'الأعضاء المنضمون خلال آخر 30 يوماً',
                                ],
                                [
                                    'key' => 'pending_invitations',
                                    'value' => 3,
                                    'label' => 'الدعوات المعلقة',
                                ],
                            ],
                            'generated_at' => '2026-12-16T12:00:00+00:00',
                        ],
                    ]
                )
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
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
