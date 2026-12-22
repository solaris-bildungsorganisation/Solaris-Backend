<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class NotificationController extends Controller
{
    #[OA\Get(
        path: '/v1/me/notifications',
        tags: ['Notifications'],
        summary: 'قائمة إشعاراتي',
        description: 'الأحدث أولاً، مع فلتر unread وcategory.',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/AcceptLanguage'),
            new OA\Parameter(name: 'unread', in: 'query', required: false, schema: new OA\Schema(type: 'boolean'), example: true),
            new OA\Parameter(name: 'category', in: 'query', required: false, schema: new OA\Schema(type: 'string'), example: 'account'),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, schema: new OA\Schema(type: 'integer'), example: 15),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'تم جلب الإشعارات',
                content: new OA\JsonContent(example: ['data' => [[
                    'id' => '9f1c2d3e-4b5a-4c6d-8e7f-0a1b2c3d4e5f',
                    'title' => 'عنوان',
                    'body' => 'نص',
                    'category' => 'account',
                    'read_at' => null,
                ]]])
            ),
            new OA\Response(ref: '#/components/responses/Unauthorized', response: 401),
            new OA\Response(ref: '#/components/responses/Forbidden', response: 403),
            new OA\Response(ref: '#/components/responses/ValidationError', response: 422),
        ]
    )]
    public function index(Request $request, NotificationService $service)
    {
        Gate::authorize('viewAny', DatabaseNotification::class);

        $data = $request->validate([
            'unread' => ['sometimes', 'boolean'],
            'category' => ['sometimes', 'string', 'max:50'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $notifications = $service->list(
            $request->user(),
            (bool) ($data['unread'] ?? false),
            $data['category'] ?? null,
            $data['per_page'] ?? 15,
        );

        return NotificationResource::collection($notifications);
    }

    #[OA\Get(
        path: '/v1/me/notifications/unread-count',
        tags: ['Notifications'],
        summary: 'عدد الإشعارات غير المقروءة',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/AcceptLanguage')],
        responses: [
            new OA\Response(
                response: 200,
                description: 'تم جلب العدد',
                content: new OA\JsonContent(example: ['data' => ['count' => 3]])
            ),
            new OA\Response(ref: '#/components/responses/Unauthorized', response: 401),
            new OA\Response(ref: '#/components/responses/Forbidden', response: 403),
        ]
    )]
    public function unreadCount(Request $request, NotificationService $service)
    {
        Gate::authorize('viewAny', DatabaseNotification::class);

        return response()->json([
            'data' => ['count' => $service->unreadCount($request->user())],
        ]);
    }

    #[OA\Patch(
        path: '/v1/me/notifications/{id}/read',
        tags: ['Notifications'],
        summary: 'تعليم إشعار كمقروء',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/AcceptLanguage'),
            new OA\Parameter(name: 'id', description: 'UUID الإشعار', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'), example: '9f1c2d3e-4b5a-4c6d-8e7f-0a1b2c3d4e5f'),
            ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'تم تعليم الإشعار كمقروء',
                content: new OA\JsonContent(example: ['data' => [
                    'id' => '9f1c2d3e-4b5a-4c6d-8e7f-0a1b2c3d4e5f',
                    'read_at' => '2026-12-22T10:15:00Z',
                ]])
            ),
            new OA\Response(ref: '#/components/responses/Unauthorized', response: 401),
            new OA\Response(ref: '#/components/responses/Forbidden', response: 403),
            new OA\Response(ref: '#/components/responses/NotFound', response: 404),
        ]
    )]
    public function markRead(Request $request, string $id, NotificationService $service)
    {
        Gate::authorize('viewAny', DatabaseNotification::class);

        $notification = $service->find($request->user(), $id);

        return new NotificationResource($service->markRead($notification));
    }

    #[OA\Post(
        path: '/v1/me/notifications/read-all',
        tags: ['Notifications'],
        summary: 'تعليم كل الإشعارات كمقروءة',
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/AcceptLanguage')],
        responses: [
            new OA\Response(response: 204, description: 'تم تعليم الكل كمقروء'),
            new OA\Response(ref: '#/components/responses/Unauthorized', response: 401),
            new OA\Response(ref: '#/components/responses/Forbidden', response: 403),
        ]
    )]
    public function readAll(Request $request, NotificationService $service)
    {
        Gate::authorize('viewAny', DatabaseNotification::class);

        $service->markAllRead($request->user());

        return response()->noContent();
    }

    #[OA\Delete(
        path: '/v1/me/notifications/{id}',
        tags: ['Notifications'],
        summary: 'حذف إشعار من قائمتي',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/AcceptLanguage'),
            new OA\Parameter(name: 'id', description: 'UUID الإشعار', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'), example: '9f1c2d3e-4b5a-4c6d-8e7f-0a1b2c3d4e5f'),
        ],
        responses: [
            new OA\Response(response: 204, description: 'تم حذف الإشعار'),
            new OA\Response(ref: '#/components/responses/Unauthorized', response: 401),
            new OA\Response(ref: '#/components/responses/Forbidden', response: 403),
            new OA\Response(ref: '#/components/responses/NotFound', response: 404),
        ]
    )]
    public function destroy(Request $request, string $id, NotificationService $service)
    {
        Gate::authorize('viewAny', DatabaseNotification::class);

        $notification = $service->find($request->user(), $id);
        $service->delete($notification);

        return response()->noContent();
    }
}
