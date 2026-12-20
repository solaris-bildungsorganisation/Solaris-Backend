<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Notifications\PreviewNotificationTemplateRequest;
use App\Http\Requests\Admin\Notifications\StoreNotificationTemplateRequest;
use App\Http\Requests\Admin\Notifications\UpdateNotificationTemplateRequest;
use App\Http\Resources\NotificationTemplateResource;
use App\Models\NotificationTemplate;
use App\Services\Notifications\NotificationAdminService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

class NotificationTemplateController extends Controller
{
    public function __construct(private readonly NotificationAdminService $service) {}

    #[OA\Get(
        path: '/v1/admin/notification-templates',
        tags: ['Admin - Notifications'],
        summary: 'عرض قوالب الإشعارات',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/AcceptLanguage'),
            new OA\Parameter(name: 'type', in: 'query', required: false, description: 'معرّف نوع الإشعار أو مفتاحه', schema: new OA\Schema(type: 'string', example: 'security.new_login')),
            new OA\Parameter(name: 'channel', in: 'query', required: false, description: 'معرّف القناة أو مفتاحها', schema: new OA\Schema(type: 'string', example: 'email')),
            new OA\Parameter(name: 'language', in: 'query', required: false, description: 'معرّف اللغة أو رمزها', schema: new OA\Schema(type: 'string', example: 'ar')),
            new OA\Parameter(name: 'active', in: 'query', required: false, description: 'تصفية حسب حالة التفعيل', schema: new OA\Schema(type: 'boolean')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'قائمة قوالب الإشعارات مع العلاقات المحمّلة',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(type: 'object')),
                    ],
                    example: [
                        'data' => [[
                            'id' => 12,
                            'notification_type_id' => 5,
                            'channel_id' => 1,
                            'language_id' => 1,
                            'subject' => 'تسجيل دخول جديد',
                            'body' => 'تم تسجيل الدخول إلى حسابك من جهاز جديد.',
                            'version' => 1,
                            'is_active' => true,
                            'created_at' => '2026-12-15T10:00:00.000000Z',
                            'updated_at' => '2026-12-15T10:00:00.000000Z',
                            'type' => [
                                'id' => 5,
                                'key' => 'security.new_login',
                                'name' => ['ar' => 'تسجيل دخول جديد', 'en' => 'New sign-in'],
                                'sensitivity' => 'personal',
                            ],
                            'channel' => [
                                'id' => 1,
                                'key' => 'in_app',
                                'name' => ['ar' => 'داخل المنصة', 'en' => 'In-app'],
                                'supports_sensitive' => true,
                            ],
                            'language' => [
                                'id' => 1,
                                'code' => 'ar',
                                'name' => ['ar' => 'العربية', 'en' => 'Arabic'],
                            ],
                            'updater' => [
                                'uuid' => '550e8400-e29b-41d4-a716-446655440000',
                                'name' => 'Admin User',
                            ],
                        ]],
                    ]
                )
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function index(Request $request)
    {
        $this->authorize('viewAny', NotificationTemplate::class);

        return NotificationTemplateResource::collection(
            $this->service->listTemplates($request->only(['type', 'channel', 'language', 'active']))
        );
    }

    #[OA\Post(
        path: '/v1/admin/notification-templates',
        tags: ['Admin - Notifications'],
        summary: 'إنشاء إصدار جديد من قالب إشعار',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/AcceptLanguage'),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                type: 'object',
                required: ['notification_type_id', 'channel_id', 'language_id', 'body'],
                properties: [
                    new OA\Property(property: 'notification_type_id', type: 'integer', example: 1),
                    new OA\Property(property: 'channel_id', type: 'integer', example: 2),
                    new OA\Property(property: 'language_id', type: 'integer', example: 1),
                    new OA\Property(property: 'subject', type: 'string', nullable: true, example: 'مرحبًا {{ name }}'),
                    new OA\Property(property: 'body', type: 'string', example: 'تفاصيل الإشعار: {{ message }}'),
                ],
                example: [
                    'notification_type_id' => 5,
                    'channel_id' => 1,
                    'language_id' => 1,
                    'subject' => 'تسجيل دخول جديد',
                    'body' => 'تم تسجيل الدخول إلى حسابك من جهاز جديد.',
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'تم إنشاء إصدار القالب',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [new OA\Property(property: 'data', type: 'object')],
                    example: [
                        'data' => [
                            'id' => 12,
                            'notification_type_id' => 5,
                            'channel_id' => 1,
                            'language_id' => 1,
                            'subject' => 'تسجيل دخول جديد',
                            'body' => 'تم تسجيل الدخول إلى حسابك من جهاز جديد.',
                            'version' => 1,
                            'is_active' => true,
                            'created_at' => '2026-12-15T10:00:00.000000Z',
                            'updated_at' => '2026-12-15T10:00:00.000000Z',
                            'type' => [
                                'id' => 5,
                                'key' => 'security.new_login',
                                'name' => ['ar' => 'تسجيل دخول جديد', 'en' => 'New sign-in'],
                                'sensitivity' => 'personal',
                            ],
                            'channel' => [
                                'id' => 1,
                                'key' => 'in_app',
                                'name' => ['ar' => 'داخل المنصة', 'en' => 'In-app'],
                                'supports_sensitive' => true,
                            ],
                            'language' => [
                                'id' => 1,
                                'code' => 'ar',
                                'name' => ['ar' => 'العربية', 'en' => 'Arabic'],
                            ],
                            'updater' => [
                                'uuid' => '550e8400-e29b-41d4-a716-446655440000',
                                'name' => 'Admin User',
                            ],
                        ],
                    ]
                )
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function store(StoreNotificationTemplateRequest $request): JsonResponse
    {
        $this->authorize('create', NotificationTemplate::class);

        $template = $this->service->createTemplateVersion($request->validated(), $request->user());

        return (new NotificationTemplateResource($template))
            ->response()
            ->setStatusCode(201);
    }

    #[OA\Patch(
        path: '/v1/admin/notification-templates/{template}',
        tags: ['Admin - Notifications'],
        summary: 'تحديث حالة قالب إشعار',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/AcceptLanguage'),
            new OA\Parameter(
                name: 'template',
                in: 'path',
                required: true,
                description: 'معرّف القالب',
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                type: 'object',
                required: ['is_active'],
                properties: [new OA\Property(property: 'is_active', type: 'boolean')],
                example: ['is_active' => false]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'تم تحديث حالة القالب',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [new OA\Property(property: 'data', type: 'object')],
                    example: [
                        'data' => [
                            'id' => 12,
                            'notification_type_id' => 5,
                            'channel_id' => 1,
                            'language_id' => 1,
                            'subject' => 'تسجيل دخول جديد',
                            'body' => 'تم تسجيل الدخول إلى حسابك من جهاز جديد.',
                            'version' => 1,
                            'is_active' => false,
                            'created_at' => '2026-12-15T10:00:00.000000Z',
                            'updated_at' => '2026-12-15T10:30:00.000000Z',
                            'type' => [
                                'id' => 5,
                                'key' => 'security.new_login',
                                'name' => ['ar' => 'تسجيل دخول جديد', 'en' => 'New sign-in'],
                                'sensitivity' => 'personal',
                            ],
                            'channel' => [
                                'id' => 1,
                                'key' => 'in_app',
                                'name' => ['ar' => 'داخل المنصة', 'en' => 'In-app'],
                                'supports_sensitive' => true,
                            ],
                            'language' => [
                                'id' => 1,
                                'code' => 'ar',
                                'name' => ['ar' => 'العربية', 'en' => 'Arabic'],
                            ],
                            'updater' => [
                                'uuid' => '550e8400-e29b-41d4-a716-446655440000',
                                'name' => 'Admin User',
                            ],
                        ],
                    ]
                )
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function update(
        UpdateNotificationTemplateRequest $request,
        NotificationTemplate $template
    ): NotificationTemplateResource {
        $this->authorize('update', $template);

        return new NotificationTemplateResource(
            $this->service->updateTemplateStatus(
                $template,
                (bool) $request->validated('is_active'),
                $request->user()
            )
        );
    }

    #[OA\Post(
        path: '/v1/admin/notification-templates/{template}/preview',
        tags: ['Admin - Notifications'],
        summary: 'معاينة قالب إشعار',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/AcceptLanguage'),
            new OA\Parameter(
                name: 'template',
                in: 'path',
                required: true,
                description: 'معرّف القالب',
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                type: 'object',
                properties: [new OA\Property(property: 'data', type: 'object', nullable: true, additionalProperties: true)],
                example: ['data' => ['name' => 'Firas', 'message' => 'ABC']]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'نص الموضوع والمتن بعد المعاينة',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [
                        new OA\Property(
                            property: 'data',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'subject', type: 'string', nullable: true),
                                new OA\Property(property: 'body', type: 'string'),
                            ],
                        ),
                    ],
                    example: [
                        'data' => [
                            'subject' => 'Hello Firas',
                            'body' => 'Code ABC',
                        ],
                    ]
                )
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function preview(
        PreviewNotificationTemplateRequest $request,
        NotificationTemplate $template
    ): JsonResponse {
        $this->authorize('view', $template);

        return response()->json([
            'data' => $this->service->previewTemplate($template, $request->validated('data') ?? []),
        ]);
    }
}
