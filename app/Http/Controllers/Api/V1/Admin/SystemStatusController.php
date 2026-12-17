<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\SystemStatusResource;
use App\Services\Admin\SystemStatusService;
use App\Services\Rbac\AccessResolver;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * ONB-02 — حالة النظام للمسؤولين.
 *
 * متحكّم رفيع (invokable): فحص صلاحية لوحة المتابعة dashboard.view الموجودة في الكتالوج،
 * ثم استدعاء الـ Service وإعادة الـ Resource فقط. كل منطق الفحصات معزول داخل
 * SystemStatusService (فشل أي فحص لا يفشل الطلب: down/degraded والرد يبقى 200).
 */
class SystemStatusController extends Controller
{
    #[OA\Get(
        path: '/v1/admin/system/status',
        operationId: 'adminSystemStatus',
        summary: 'حالة النظام بنظرة واحدة للمسؤولين',
        description: 'Requires the dashboard.view permission. فحص قاعدة البيانات مع زمن الاستجابة، '
            .'وفحص الكاش بدورة كاملة (كتابة ثم قراءة ثم حذف)، وعدد المهام المنتظرة في طوابير '
            .'notifications وreports وdefault، وعدد المهام الفاشلة، مع نسخة التطبيق والبيئة والوقت. '
            .'فشل أي فحص يظهر down والحالة العامة degraded والرد يبقى 200. '
            .'لا يُعاد أي قدر حساس؛ الأخطاء تُسجَّل في الـ log فقط.',
        security: [['bearerAuth' => []]],
        tags: ['Admin - System'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'حالة النظام — ok أو degraded، والرد 200 في الحالتين',
                content: new OA\JsonContent(
                    required: ['data'],
                    properties: [
                        new OA\Property(
                            property: 'data',
                            type: 'object',
                            required: ['status', 'checks', 'application'],
                            properties: [
                                new OA\Property(property: 'status', type: 'string', enum: ['ok', 'degraded'], example: 'ok'),
                                new OA\Property(
                                    property: 'checks',
                                    type: 'object',
                                    required: ['database', 'cache', 'queues', 'failed_jobs'],
                                    properties: [
                                        new OA\Property(
                                            property: 'database',
                                            type: 'object',
                                            properties: [
                                                new OA\Property(property: 'status', type: 'string', enum: ['ok', 'down'], example: 'ok'),
                                                new OA\Property(property: 'latency_ms', type: 'integer', example: 3),
                                            ]
                                        ),
                                        new OA\Property(
                                            property: 'cache',
                                            type: 'object',
                                            properties: [
                                                new OA\Property(property: 'status', type: 'string', enum: ['ok', 'down'], example: 'ok'),
                                            ]
                                        ),
                                        new OA\Property(
                                            property: 'queues',
                                            type: 'object',
                                            properties: [
                                                new OA\Property(property: 'status', type: 'string', enum: ['ok', 'down'], example: 'ok'),
                                                new OA\Property(
                                                    property: 'pending',
                                                    type: 'object',
                                                    properties: [
                                                        new OA\Property(property: 'default', type: 'integer', example: 0),
                                                        new OA\Property(property: 'notifications', type: 'integer', example: 2),
                                                        new OA\Property(property: 'reports', type: 'integer', example: 0),
                                                    ]
                                                ),
                                            ]
                                        ),
                                        new OA\Property(
                                            property: 'failed_jobs',
                                            type: 'object',
                                            properties: [
                                                new OA\Property(property: 'status', type: 'string', enum: ['ok', 'down'], example: 'ok'),
                                                new OA\Property(property: 'count', type: 'integer', example: 0),
                                            ]
                                        ),
                                    ]
                                ),
                                new OA\Property(
                                    property: 'application',
                                    type: 'object',
                                    properties: [
                                        new OA\Property(property: 'version', type: 'string', example: '1.0.0'),
                                        new OA\Property(property: 'environment', type: 'string', example: 'production'),
                                        new OA\Property(property: 'time', type: 'string', example: '2026-12-15T10:30:00+02:00'),
                                    ]
                                ),
                            ]
                        ),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Unauthenticated.'),
            new OA\Response(response: 403, description: 'Missing dashboard.view permission.'),
        ],
    )]
    public function __invoke(Request $request, SystemStatusService $service): SystemStatusResource
    {
        $user = $request->user();

        abort_unless($user instanceof \App\Models\User
            && app(AccessResolver::class)->for($user)->has('dashboard.view'), 403);

        return new SystemStatusResource($service->status());
    }
}
