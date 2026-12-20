<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Notifications\UpdateNotificationTypeRequest;
use App\Http\Resources\NotificationTypeResource;
use App\Models\NotificationType;
use App\Services\Notifications\NotificationAdminService;
use OpenApi\Attributes as OA;

class NotificationTypeController extends Controller
{
    public function __construct(private readonly NotificationAdminService $service) {}

    #[OA\Get(
        path: '/v1/admin/notification-types',
        tags: ['Admin - Notifications'],
        summary: 'عرض أنواع الإشعارات',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/AcceptLanguage'),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'قائمة أنواع الإشعارات مع عدد القوالب النشطة',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(type: 'object')),
                    ],
                    example: [
                        'data' => [[
                            'id' => 5,
                            'key' => 'security.new_login',
                            'category' => 'security',
                            'name' => ['ar' => 'تسجيل دخول جديد', 'en' => 'New sign-in'],
                            'description' => ['ar' => 'إشعار عند تسجيل الدخول', 'en' => 'Notification for a new sign-in'],
                            'sensitivity' => 'personal',
                            'is_mandatory' => true,
                            'default_channels' => ['in_app', 'email'],
                            'is_active' => true,
                            'active_templates_count' => 2,
                            'created_at' => '2026-12-15T10:00:00.000000Z',
                            'updated_at' => '2026-12-15T10:00:00.000000Z',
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
    public function index()
    {
        $this->authorize('viewAny', NotificationType::class);

        return NotificationTypeResource::collection($this->service->listTypes());
    }

    #[OA\Patch(
        path: '/v1/admin/notification-types/{type}',
        tags: ['Admin - Notifications'],
        summary: 'تحديث إعدادات نوع إشعار',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/AcceptLanguage'),
            new OA\Parameter(
                name: 'type',
                in: 'path',
                required: true,
                description: 'معرّف نوع الإشعار',
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                type: 'object',
                properties: [
                    new OA\Property(property: 'name', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'string')),
                    new OA\Property(property: 'description', type: 'object', nullable: true, additionalProperties: new OA\AdditionalProperties(type: 'string')),
                    new OA\Property(property: 'default_channels', type: 'array', items: new OA\Items(type: 'string')),
                    new OA\Property(property: 'is_active', type: 'boolean'),
                ],
                example: [
                    'name' => ['ar' => 'تسجيل دخول جديد', 'en' => 'Updated sign-in'],
                    'description' => ['ar' => 'إشعار عند تسجيل الدخول', 'en' => 'Notification for a new sign-in'],
                    'default_channels' => ['in_app'],
                    'is_active' => false,
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'تم تحديث نوع الإشعار',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [new OA\Property(property: 'data', type: 'object')],
                    example: [
                        'data' => [
                            'id' => 5,
                            'key' => 'security.new_login',
                            'category' => 'security',
                            'name' => ['ar' => 'تسجيل دخول جديد', 'en' => 'Updated sign-in'],
                            'description' => ['ar' => 'إشعار عند تسجيل الدخول', 'en' => 'Notification for a new sign-in'],
                            'sensitivity' => 'personal',
                            'is_mandatory' => true,
                            'default_channels' => ['in_app'],
                            'is_active' => false,
                            'active_templates_count' => 2,
                            'created_at' => '2026-12-15T10:00:00.000000Z',
                            'updated_at' => '2026-12-15T10:30:00.000000Z',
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
    public function update(UpdateNotificationTypeRequest $request, NotificationType $type): NotificationTypeResource
    {
        $this->authorize('update', $type);

        return new NotificationTypeResource(
            $this->service->updateType($type, $request->validated(), $request->user())
        );
    }
}
